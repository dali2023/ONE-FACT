<?php

namespace App\Controller;

use App\Entity\Company;
use App\Entity\WebhookDelivery;
use App\Entity\WebhookEndpoint;
use App\Service\AccessService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\WebhookService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1 — webhooks sortants : CRUD des points d'entrée, journal des livraisons,
 * test, relance des échecs. Signature HMAC SHA-256 (X-OneFact-Signature).
 */
#[Route('/api/v1')]
class ApiWebhookController extends BaseController
{
    use ApiConcern;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly WebhookService $webhooks,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/webhooks', name: 'api_webhooks', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $company = $this->company();
        $endpoints = $this->em->getRepository(WebhookEndpoint::class)->findBy(['company' => $company], ['id' => 'DESC']);
        $data = array_map(fn (WebhookEndpoint $e) => $this->presenter->webhook($e, true), $endpoints);

        return new JsonResponse([
            'data' => $data,
            'meta' => ['total' => count($data), 'events' => WebhookService::EVENTS],
        ]);
    }

    #[Route('/webhooks', name: 'api_webhooks_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $url = $this->validateUrl($payload['url'] ?? null);
        $events = array_key_exists('events', $payload) ? $this->parseEvents($payload['events'], true) : ['*'];
        $secret = $this->cleanString($payload['secret'] ?? null);
        if ($secret !== null && mb_strlen($secret) > 120) {
            throw new \DomainException('Le secret ne doit pas dépasser 120 caractères.');
        }
        $endpoint = new WebhookEndpoint();
        $endpoint->company = $company;
        $endpoint->name = $this->limit($this->cleanString($payload['name'] ?? $payload['label'] ?? null), 120);
        $endpoint->url = $url;
        $endpoint->secret = $secret ?? $this->generateSecret();
        $endpoint->events = $events;
        $endpoint->active = array_key_exists('active', $payload) ? $this->boolValue($payload['active'], true) : true;
        $endpoint->description = $this->cleanString($payload['description'] ?? null);
        $this->em->persist($endpoint);
        $this->em->flush();
        $this->audit->log('create', 'webhook_endpoint', $endpoint->id, sprintf('Webhook « %s » créé vers %s (API)', $endpoint->name ?? 'sans nom', $endpoint->url), [
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'active' => $endpoint->active,
        ], $user, $company);

        $body = ['data' => $this->presenter->webhook($endpoint, true)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/webhooks/'.$endpoint->id]);
    }

    #[Route('/webhooks/{id}', name: 'api_webhook_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $endpoint = $this->findEndpoint($id, $this->company());
        $payload = $this->presenter->webhook($endpoint, true);
        $recent = $this->em->getRepository(WebhookDelivery::class)->findBy(['endpoint' => $endpoint], ['id' => 'DESC'], 10);
        $payload['deliveries'] = array_map(fn (WebhookDelivery $d) => $this->presenter->webhookDelivery($d), $recent);

        return new JsonResponse(['data' => $payload]);
    }

    #[Route('/webhooks/{id}', name: 'api_webhooks_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        $endpoint = $this->findEndpoint($id, $company);
        $payload = $this->payload($request);
        if (array_key_exists('url', $payload)) {
            $endpoint->url = $this->validateUrl($payload['url']);
        }
        if (array_key_exists('name', $payload) || array_key_exists('label', $payload)) {
            $endpoint->name = $this->limit($this->cleanString($payload['name'] ?? $payload['label'] ?? null), 120);
        }
        if (array_key_exists('events', $payload)) {
            $endpoint->events = $this->parseEvents($payload['events'], false);
        }
        if (array_key_exists('active', $payload)) {
            $endpoint->active = $this->boolValue($payload['active'], true);
        }
        if (array_key_exists('description', $payload)) {
            $endpoint->description = $this->cleanString($payload['description'] ?? null);
        }
        if (array_key_exists('secret', $payload)) {
            $secret = $this->cleanString($payload['secret']);
            if ($secret !== null) {
                if (mb_strlen($secret) > 120) {
                    throw new \DomainException('Le secret ne doit pas dépasser 120 caractères.');
                }
                $endpoint->secret = $secret;
            }
        }
        $this->em->flush();
        $this->audit->log('update', 'webhook_endpoint', $endpoint->id, sprintf('Webhook « %s » modifié (API)', $endpoint->name ?? 'sans nom'), [
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'active' => $endpoint->active,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->webhook($endpoint, true)]);
    }

    #[Route('/webhooks/{id}', name: 'api_webhooks_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        $endpoint = $this->findEndpoint($id, $company);
        $label = $endpoint->name ?? $endpoint->url;
        $endpointId = $endpoint->id;
        foreach ($this->em->getRepository(WebhookDelivery::class)->findBy(['endpoint' => $endpoint]) as $delivery) {
            $this->em->remove($delivery);
        }
        $this->em->flush();
        $this->em->remove($endpoint);
        $this->em->flush();
        $this->audit->log('delete', 'webhook_endpoint', $endpointId, sprintf('Webhook « %s » supprimé (API)', $label), [], $user, $company);

        return new JsonResponse(null, 204);
    }

    #[Route('/webhooks/{id}/deliveries', name: 'api_webhook_deliveries', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function deliveries(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $endpoint = $this->findEndpoint($id, $this->company());
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = min(100, max(1, $request->query->getInt('per_page', 20)));
        $status = trim((string) $request->query->get('status', ''));
        $qb = $this->em->createQueryBuilder()->from(WebhookDelivery::class, 'd')
            ->andWhere('d.endpoint = :endpoint')->setParameter('endpoint', $endpoint);
        if ($status !== '') {
            if (!in_array($status, ['pending', 'delivered', 'failed'], true)) {
                throw new \DomainException('Statut de livraison invalide (pending, delivered ou failed).');
            }
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }
        $total = (int) (clone $qb)->select('COUNT(d.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = $qb->select('d')->orderBy('d.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return new JsonResponse([
            'data' => array_map(fn (WebhookDelivery $d) => $this->presenter->webhookDelivery($d), $rows),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages],
        ]);
    }

    #[Route('/webhooks/{id}/test', name: 'api_webhook_test', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function test(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        $endpoint = $this->findEndpoint($id, $company);
        $payload = $this->payload($request);
        $message = $this->cleanString($payload['message'] ?? null) ?? 'Test de webhook ONE FACT';
        $delivery = $this->webhooks->dispatch($endpoint, 'webhook.test', [
            'message' => $message,
            'endpoint_id' => $endpoint->id,
            'triggered_by' => ['id' => $user->id, 'name' => $user->name],
        ]);
        $this->audit->log('api', 'webhook_endpoint', $endpoint->id, sprintf('Test webhook « %s » : %s', $endpoint->name ?? $endpoint->url, $delivery->status), [
            'delivery_id' => $delivery->id,
            'response_code' => $delivery->responseCode,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->webhookDelivery($delivery)], 201);
    }

    #[Route('/webhooks/{id}/retry', name: 'api_webhook_retry', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function retry(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        $endpoint = $this->findEndpoint($id, $company);
        $payload = $this->payload($request);
        $limit = isset($payload['limit']) ? (int) $payload['limit'] : 20;
        $limit = min(100, max(1, $limit));
        $count = $this->webhooks->retryFailed($endpoint, $limit);
        $this->audit->log('api', 'webhook_endpoint', $endpoint->id, sprintf('Relance de %d livraison(s) en échec pour le webhook « %s »', $count, $endpoint->name ?? $endpoint->url), [
            'retried' => $count,
        ], $user, $company);

        return new JsonResponse([
            'data' => ['retried' => $count],
            'message' => sprintf('%d livraison(s) en échec relancée(s).', $count),
        ]);
    }

    #[Route('/webhooks/{id}/deliveries/{delivery}/retry', name: 'api_webhook_delivery_retry', methods: ['POST'], requirements: ['id' => '\d+', 'delivery' => '\d+'])]
    public function retryDelivery(int $id, int $delivery, Request $request): JsonResponse
    {
        $this->requirePermission('admin.settings');
        $user = $this->currentUser();
        $company = $this->company();
        $endpoint = $this->findEndpoint($id, $company);
        $entity = $this->em->getRepository(WebhookDelivery::class)->find($delivery);
        if (!$entity || $entity->endpoint?->id !== $endpoint->id) {
            throw new NotFoundHttpException('Livraison introuvable.');
        }
        $entity->attempts++;
        $entity = $this->webhooks->deliver($entity);
        $this->audit->log('api', 'webhook_endpoint', $endpoint->id, sprintf('Relance manuelle de la livraison #%d (%s) : %s', $entity->id, $entity->event, $entity->status), [
            'delivery_id' => $entity->id,
            'status' => $entity->status,
            'response_code' => $entity->responseCode,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->webhookDelivery($entity)]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function findEndpoint(int $id, Company $company): WebhookEndpoint
    {
        $endpoint = $this->em->getRepository(WebhookEndpoint::class)->find($id);
        if (!$endpoint || $endpoint->company?->id !== $company->id) {
            throw new NotFoundHttpException('Webhook introuvable.');
        }

        return $endpoint;
    }

    private function validateUrl(mixed $raw): string
    {
        $url = trim((string) ($raw ?? ''));
        if ($url === '') {
            throw new \DomainException('L’URL (url) du webhook est obligatoire.');
        }
        if (mb_strlen($url) > 500) {
            throw new \DomainException('L’URL du webhook ne doit pas dépasser 500 caractères.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            throw new \DomainException('URL de webhook invalide (http:// ou https:// attendu).');
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new \DomainException('URL de webhook invalide.');
        }

        return $url;
    }

    /** @return list<string> */
    private function parseEvents(mixed $raw, bool $defaultAll): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            if ($defaultAll) {
                return ['*'];
            }
            throw new \DomainException('Le champ events ne peut pas être vide (utilisez ["*"] pour tous les événements).');
        }
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            throw new \DomainException('Le champ events doit être une liste d’événements.');
        }
        $events = [];
        foreach ($raw as $event) {
            if (!is_scalar($event)) {
                continue;
            }
            $event = trim((string) $event);
            if ($event === '') {
                continue;
            }
            $this->assertEvent($event);
            if (!in_array($event, $events, true)) {
                $events[] = $event;
            }
        }
        if ($events === []) {
            if ($defaultAll) {
                return ['*'];
            }
            throw new \DomainException('Le champ events ne peut pas être vide (utilisez ["*"] pour tous les événements).');
        }

        return $events;
    }

    private function assertEvent(string $event): void
    {
        if (mb_strlen($event) > 80) {
            throw new \DomainException('Nom d’événement trop long.');
        }
        if ($event === '*' || in_array($event, WebhookService::EVENTS, true)) {
            return;
        }
        if (str_ends_with($event, '*')) {
            $prefix = substr($event, 0, -1);
            if ($prefix !== '' && !str_contains($prefix, '*')) {
                foreach (WebhookService::EVENTS as $known) {
                    if (str_starts_with($known, $prefix)) {
                        return;
                    }
                }
            }
        }

        throw new \DomainException('Événement webhook inconnu : '.$event.'. Événements disponibles : '.implode(', ', WebhookService::EVENTS).'.');
    }

    private function generateSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(20));
    }

    private function limit(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }
}
