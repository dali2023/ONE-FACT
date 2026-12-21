<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Notification client par WhatsApp : lien wa.me pré-rempli (mode « link ») ou envoi
 * automatique via la WhatsApp Business Cloud API (mode « api »). Chaque envoi est journalisé.
 * Note API : un message texte libre n'est délivré que dans la fenêtre de 24 h suivant un message
 * du client ; hors fenêtre, Meta exige un modèle approuvé (hors périmètre de ce service).
 */
class WhatsAppService
{
    public const API_VERSION = 'v20.0';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
        private readonly AuditService $audit,
    ) {
    }

    /** Numéro au format international sans « + » (chiffres uniquement), ou null si inexploitable. */
    public static function normalizeNumber(?string $phone, ?string $defaultPrefix = null): ?string
    {
        $raw = trim((string) $phone);
        if ($raw === '') {
            return null;
        }
        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }
        if (!$international) {
            $prefix = preg_replace('/\D/', '', (string) $defaultPrefix);
            if ($prefix === '') {
                return null; // numéro local sans indicatif configuré : ambigu
            }
            $digits = $prefix.ltrim($digits, '0');
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    public function invoiceMessage(Company $company, CommercialDocument $invoice): string
    {
        $balance = $this->invoices->getBalance($invoice);
        $decimals = AmountService::decimalsFor($company);
        $msg = sprintf('Bonjour %s, ', $invoice->thirdParty?->contactName ?: ($invoice->thirdParty?->name ?? ''));
        $msg .= sprintf('votre facture %s du %s (%s %s TTC) ', $invoice->number, $invoice->issueDate->format('d/m/Y'), number_format((float) $invoice->total, $decimals, ',', ' '), $invoice->currency);
        if ($invoice->dueDate && $this->invoices->isOverdue($invoice)) {
            $msg .= sprintf('est échue depuis le %s ; solde à régler : %s %s.', $invoice->dueDate->format('d/m/Y'), number_format($balance, $decimals, ',', ' '), $invoice->currency);
        } else {
            $msg .= sprintf('est disponible ; solde à régler : %s %s%s.', number_format($balance, $decimals, ',', ' '), $invoice->currency, $invoice->dueDate ? ', échéance le '.$invoice->dueDate->format('d/m/Y') : '');
        }

        return $msg.' Cordialement, '.$company->name;
    }

    /**
     * @return array{url: ?string, log: EmailLog} url non nul en mode « link » (redirection vers WhatsApp)
     */
    public function notifyInvoice(Company $company, CommercialDocument $invoice, ?User $user = null): array
    {
        if ($company->whatsappMode === 'off') {
            throw new \DomainException('La notification WhatsApp n’est pas activée (Paramètres de la société).');
        }
        if ($invoice->type !== 'invoice' || !in_array($invoice->status, ['validated', 'partially_paid'], true)) {
            throw new \DomainException('Seule une facture ouverte peut être notifiée.');
        }
        $number = self::normalizeNumber($invoice->thirdParty?->phone, $company->whatsappCountryPrefix);
        if ($number === null) {
            throw new \DomainException(sprintf('Numéro WhatsApp invalide pour %s : saisissez-le au format international (+33…) ou renseignez l’indicatif pays par défaut.', $invoice->thirdParty?->name ?? 'le client'));
        }
        $text = $this->invoiceMessage($company, $invoice);

        $log = new EmailLog();
        $log->company = $company;
        $log->thirdParty = $invoice->thirdParty;
        $log->document = $invoice;
        $log->user = $user;
        $log->type = 'reminder';
        $log->channel = 'whatsapp';
        $log->toEmail = '+'.$number;
        $log->subject = 'WhatsApp — '.$invoice->number;
        $log->body = $text;

        $url = null;
        if ($company->whatsappMode === 'link') {
            $log->status = 'logged';
            $url = 'https://wa.me/'.$number.'?text='.rawurlencode($text);
        } else {
            [$ok, $error] = $this->callApi($company, $number, $text);
            $log->status = $ok ? 'sent' : 'failed';
            $log->error = $error;
            $log->sentAt = $ok ? new \DateTimeImmutable() : null;
        }
        $this->em->persist($log);
        $this->em->flush();
        $this->audit->log('update', 'document', $invoice->id, sprintf('Notification WhatsApp %s pour la facture %s (%s)', $company->whatsappMode === 'api' ? 'envoyée' : 'préparée', $invoice->number, $log->status));

        return ['url' => $url, 'log' => $log];
    }

    /** @return array{0: bool, 1: ?string} */
    private function callApi(Company $company, string $number, string $text): array
    {
        if (!$company->whatsappPhoneId || !$company->whatsappToken) {
            return [false, 'Identifiant du numéro ou jeton d’accès WhatsApp non configuré.'];
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer ".$company->whatsappToken."\r\n",
            'content' => json_encode(['messaging_product' => 'whatsapp', 'to' => $number, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => $text]], JSON_UNESCAPED_UNICODE),
            'timeout' => 10,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents(sprintf('https://graph.facebook.com/%s/%s/messages', self::API_VERSION, rawurlencode($company->whatsappPhoneId)), false, $context);
        if ($response === false) {
            return [false, 'API WhatsApp injoignable.'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status >= 200 && $status < 300) {
            return [true, null];
        }
        $data = json_decode($response, true);

        return [false, mb_substr((string) ($data['error']['message'] ?? 'Réponse HTTP '.$status), 0, 300)];
    }
}
