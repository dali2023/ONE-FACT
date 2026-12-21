<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookEndpoint;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Webhooks sortants : abonnements par société, livraison HTTP POST signée HMAC SHA-256.
 *
 * En-têtes : X-OneFact-Event, X-OneFact-Delivery, X-OneFact-Signature: sha256=…
 */
class WebhookService
{
    public const EVENTS = [
        'document.created',
        'document.updated',
        'document.validated',
        'document.cancelled',
        'document.transformed',
        'payment.created',
        'payment.updated',
        'payment.cancelled',
        'payment.refunded',
        'payment.reconciled',
        'stock.movement',
        'webhook.test',
    ];

    public function __construct(private readonly EntityManagerInterface $em, private readonly ?JobQueue $queue = null, private readonly bool $async = false)
    {
    }

    /**
     * Diffuse un événement aux points d'entrée abonnés de la société.
     *
     * @param array<string, mixed> $data
     * @return list<WebhookDelivery>
     */
    public function dispatchEvent(Company $company, string $event, array $data): array
    {
        /** @var list<WebhookEndpoint> $endpoints */
        $endpoints = $this->em->getRepository(WebhookEndpoint::class)->findBy(['company' => $company, 'active' => true]);
        $deliveries = [];
        foreach ($endpoints as $endpoint) {
            if (!$endpoint->isSubscribed($event)) {
                continue;
            }
            $deliveries[] = $this->dispatch($endpoint, $event, $data);
        }

        return $deliveries;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function dispatch(WebhookEndpoint $endpoint, string $event, array $data): WebhookDelivery
    {
        $company = $endpoint->company;
        $payload = [
            'id' => 'evt_'.bin2hex(random_bytes(8)),
            'event' => $event,
            'occurred_at' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'company_id' => $company?->id,
            'company_code' => $company?->code,
            'data' => $data,
        ];
        $delivery = new WebhookDelivery();
        $delivery->endpoint = $endpoint;
        $delivery->event = $event;
        $delivery->payload = $payload;
        $delivery->status = 'pending';
        $this->em->persist($delivery);
        $this->em->flush();
        if ($this->async && $this->queue) {
            $this->queue->enqueue('webhook', ['delivery_id' => $delivery->id]);

            return $delivery;
        }
        $this->deliver($delivery);

        return $delivery;
    }

    /**
     * Livre (ou relivre) une remise.
     */
    public function deliver(WebhookDelivery $delivery): WebhookDelivery
    {
        $endpoint = $delivery->endpoint;
        if (!$endpoint) {
            $delivery->status = 'failed';
            $delivery->error = 'Point d’entrée supprimé.';
            $this->em->flush();

            return $delivery;
        }
        $body = json_encode($delivery->payload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}';
        $signature = $endpoint->secret ? 'sha256='.hash_hmac('sha256', $body, $endpoint->secret) : '';
        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'User-Agent: ONE-FACT-Webhook/1.0',
            'X-OneFact-Event: '.$delivery->event,
            'X-OneFact-Delivery: '.$delivery->id,
        ];
        if ($signature !== '') {
            $headers[] = 'X-OneFact-Signature: '.$signature;
        }

        $started = microtime(true);
        $status = 0;
        $responseBody = null;
        $error = null;
        if (!function_exists('curl_init')) {
            $error = 'Extension cURL indisponible.';
        } else {
            $ch = curl_init($endpoint->url);
            if ($ch === false) {
                $error = 'Initialisation cURL impossible.';
            } else {
                curl_setopt_array($ch, [
                    \CURLOPT_POST => true,
                    \CURLOPT_POSTFIELDS => $body,
                    \CURLOPT_HTTPHEADER => $headers,
                    \CURLOPT_RETURNTRANSFER => true,
                    \CURLOPT_FOLLOWLOCATION => false,
                    \CURLOPT_CONNECTTIMEOUT => 2,
                    \CURLOPT_TIMEOUT => 4,
                    \CURLOPT_SSL_VERIFYPEER => true,
                    \CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $raw = curl_exec($ch);
                if (is_string($raw)) {
                    $responseBody = mb_substr($raw, 0, 2000);
                }
                $status = (int) curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
                if ($raw === false) {
                    $error = curl_error($ch) ?: 'Échec de la requête HTTP.';
                }
                curl_close($ch);
            }
        }
        $delivery->durationMs = (int) round((microtime(true) - $started) * 1000);
        $delivery->responseCode = $status > 0 ? $status : null;
        $masker = new SensitiveDataMasker();
        $delivery->responseBody = $responseBody !== null ? $masker->maskString($responseBody) : null;
        $delivery->error = $error !== null ? $masker->maskString($error) : null;
        $delivery->status = $error === null && $status >= 200 && $status < 300 ? 'delivered' : 'failed';
        if ($delivery->status === 'delivered') {
            $delivery->deliveredAt = new \DateTimeImmutable();
        }
        $endpoint->lastDeliveryAt = new \DateTimeImmutable();
        $endpoint->lastStatus = $delivery->status;
        $this->em->flush();

        return $delivery;
    }

    /** Relivre les remises en échec d'un point d'entrée (limité). */
    public function retryFailed(WebhookEndpoint $endpoint, int $limit = 20): int
    {
        $deliveries = $this->em->getRepository(WebhookDelivery::class)->findBy(
            ['endpoint' => $endpoint, 'status' => 'failed'],
            ['id' => 'ASC'],
            $limit
        );
        $count = 0;
        foreach ($deliveries as $delivery) {
            $delivery->attempts++;
            $this->deliver($delivery);
            $count++;
        }

        return $count;
    }
}
