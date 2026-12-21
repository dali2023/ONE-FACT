<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Relances clients et envoi de factures par e-mail avec PDF joint.
 */
class ReminderService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
        private readonly PdfService $pdf,
        private readonly MailService $mail,
        private readonly AuditService $audit,
        private readonly DunningService $dunning,
    ) {
    }

    public function sendInvoice(Company $company, CommercialDocument $invoice, ?User $user = null, ?string $customMessage = null): EmailLog
    {
        $this->assertInvoice($company, $invoice);
        if ($invoice->status === 'draft') {
            throw new \DomainException('Une facture brouillon ne peut pas être envoyée au client.');
        }
        $email = trim((string) $invoice->thirdParty?->email);
        if ($email === '') {
            throw new \DomainException(sprintf('Le client %s n’a pas d’adresse e-mail.', $invoice->thirdParty?->name ?? ''));
        }
        $balance = $invoice->status === 'cancelled' ? 0.0 : $this->invoices->getBalance($invoice);
        $formattedTotal = $this->money($company, (float) $invoice->total);
        $subject = sprintf('Votre facture %s — %s', $invoice->number, $company->name);
        $body = '<p>Bonjour'.($invoice->thirdParty?->contactName ? ' '.$this->e($invoice->thirdParty->contactName) : '').',</p>'
            .'<p>Vous trouverez en pièce jointe votre facture <strong>'.$this->e($invoice->number).'</strong> du '.$this->date($invoice->issueDate).' d’un montant de <strong>'.$formattedTotal.' '.$this->e($invoice->currency).'</strong> TTC.</p>';
        if ($invoice->dueDate) {
            $body .= '<p>Échéance : '.$this->date($invoice->dueDate).'.</p>';
        }
        $penalty = $this->invoices->getLatePenalty($invoice, $today);
        if ($penalty['total'] > 0) {
            $body .= '<p>Conformément à nos conditions, des pénalités de retard sont exigibles : intérêts '.$this->money($company, $penalty['interest']).' '.$this->e($invoice->currency)
                .($penalty['fee'] > 0 ? ' et indemnité forfaitaire de recouvrement '.$this->money($company, $penalty['fee']).' '.$this->e($invoice->currency) : '').'.</p>';
        }
        if ($customMessage) {
            $body .= '<p>'.nl2br($this->e($customMessage)).'</p>';
        }
        $body .= '<p>Cordialement,<br>'.$this->e($company->name).'</p>';

        return $this->mail->send(
            $company,
            $email,
            $subject,
            $body,
            'invoice',
            [$this->invoicePdf($invoice)],
            $invoice->thirdParty,
            $invoice,
            $user,
            $company->email
        );
    }

    public function sendReminder(Company $company, CommercialDocument $invoice, ?User $user = null, ?string $customMessage = null, ?\DateTimeImmutable $today = null, ?\App\Entity\DunningLevel $level = null): EmailLog
    {
        $this->assertInvoice($company, $invoice);
        if (!in_array($invoice->status, ['validated', 'partially_paid'], true)) {
            throw new \DomainException('Seule une facture ouverte (non soldée) peut faire l’objet d’une relance.');
        }
        $balance = $this->invoices->getBalance($invoice);
        if ($balance <= AmountService::tolerance($company) || $invoice->status === 'cancelled') {
            throw new \DomainException('Cette facture est déjà soldée : aucune relance à envoyer.');
        }
        $email = trim((string) $invoice->thirdParty?->email);
        if ($email === '') {
            throw new \DomainException(sprintf('Le client %s n’a pas d’adresse e-mail.', $invoice->thirdParty?->name ?? ''));
        }
        $today ??= new \DateTimeImmutable('today');
        $overdue = $invoice->dueDate ? max(0, (int) $invoice->dueDate->diff($today)->format('%r%a')) : 0;
        $subject = sprintf('Relance facture %s — %s', $invoice->number, $company->name);
        $custom = null;
        if ($level) {
            $vars = ['{numero}' => $invoice->number, '{client}' => (string) $invoice->thirdParty?->name, '{solde}' => $this->money($company, $balance), '{devise}' => $invoice->currency,
                '{echeance}' => $invoice->dueDate ? $this->date($invoice->dueDate) : '', '{retard}' => (string) $overdue, '{societe}' => $company->name];
            $subject = strtr($level->subject, $vars);
            $custom = strtr($level->body, $vars);
        }
        $body = '<p>Bonjour'.($invoice->thirdParty?->contactName ? ' '.$this->e($invoice->thirdParty->contactName) : '').',</p>'
            .'<p>Notre facture <strong>'.$this->e($invoice->number).'</strong>'.($invoice->dueDate ? ' du '.$this->date($invoice->issueDate).', échue le '.$this->date($invoice->dueDate) : '').', présente à ce jour un solde restant dû de <strong>'.$this->money($company, $balance).' '.$this->e($invoice->currency).'</strong>.</p>';
        if ($overdue > 0) {
            $body .= '<p>Elle est en retard de '.$overdue.' jour'.($overdue > 1 ? 's' : '').'.</p>';
        }
        if ($custom) {
            $body .= '<p>'.nl2br($this->e($custom)).'</p>';
        }
        if ($customMessage) {
            $body .= '<p>'.nl2br($this->e($customMessage)).'</p>';
        }
        $body .= '<p>Merci de procéder à son règlement dans les meilleurs délais. La facture est de nouveau jointe au présent message.</p>'
            .'<p>Cordialement,<br>'.$this->e($company->name).'</p>';

        $log = $this->mail->send(
            $company,
            $email,
            $subject,
            $body,
            'reminder',
            [$this->invoicePdf($invoice)],
            $invoice->thirdParty,
            $invoice,
            $user,
            $company->email
        );
        $invoice->lastReminderAt = new \DateTimeImmutable();
        if ($level) {
            $invoice->reminderLevel = max($invoice->reminderLevel, $level->level);
        }
        $this->em->flush();

        $this->audit->log('reminder', 'invoice', $invoice->id, sprintf('Relance e-mail %s pour la facture %s — solde %s %s', $log->status === 'failed' ? 'en échec' : 'envoyée', $invoice->number, $this->money($company, $balance), $invoice->currency), [
            'invoice' => $invoice->number,
            'third_party' => $invoice->thirdParty?->name,
            'balance' => $balance,
            'email_status' => $log->status,
            'email_to' => $email,
        ], $user, $company);

        return $log;
    }

    /**
     * Envoie les relances automatiques pour les sociétés où l'option est activée :
     * factures échues depuis reminderDelayDays et non relancées depuis ce délai.
     *
     * @return array{companies: int, sent: int, skipped: int, errors: list<string>, logs: list<EmailLog>}
     */
    public function sendDueReminders(?Company $company = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $result = ['companies' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => [], 'logs' => []];
        $companies = $company ? [$company] : $this->em->getRepository(Company::class)->findBy(['remindersEnabled' => true]);
        foreach ($companies as $current) {
            if (!$current->remindersEnabled) {
                continue;
            }
            $result['companies']++;
            $delay = max(0, (int) $current->reminderDelayDays);
            $levels = $this->em->getRepository(\App\Entity\DunningLevel::class)->findBy(['company' => $current, 'active' => true], ['daysAfterDue' => 'ASC']);
            $cutoff = $levels ? $today : $today->modify('-'.$delay.' days');
            $logs = $this->em->createQueryBuilder()
                ->select('d')
                ->from(CommercialDocument::class, 'd')
                ->andWhere('d.company = :company')
                ->andWhere('d.type = :type')
                ->andWhere('d.status IN (:statuses)')
                ->andWhere('d.dueDate IS NOT NULL')
                ->andWhere('d.dueDate <= :cutoff')
                ->setParameter('company', $current)
                ->setParameter('type', 'invoice')
                ->setParameter('statuses', ['validated', 'partially_paid'])
                ->setParameter('cutoff', $cutoff)
                ->orderBy('d.dueDate', 'ASC')
                ->getQuery()
                ->getResult();
            foreach ($logs as $invoice) {
                if ($this->dunning->isSuspended($invoice, $today)) {
                    $result['skipped']++;
                    continue;
                }
                $level = null;
                if ($levels) {
                    $late = $invoice->dueDate ? (int) $invoice->dueDate->diff($today)->format('%r%a') : 0;
                    foreach ($levels as $cand) {
                        if ($cand->daysAfterDue <= $late && $cand->level > $invoice->reminderLevel) {
                            $level = $cand;
                        }
                    }
                    if (!$level) {
                        $result['skipped']++;
                        continue;
                    }
                } elseif ($invoice->lastReminderAt !== null && $invoice->lastReminderAt >= $today->modify('-'.$delay.' days')) {
                    $result['skipped']++;
                    continue;
                }
                if ($this->invoices->getBalance($invoice) <= AmountService::tolerance($current)) {
                    $result['skipped']++;
                    continue;
                }
                if (trim((string) $invoice->thirdParty?->email) === '') {
                    $result['skipped']++;
                    continue;
                }
                try {
                    $log = $this->sendReminder($current, $invoice, null, null, $today, $level);
                    $result['logs'][] = $log;
                    if ($log->status === 'failed') {
                        $result['errors'][] = $invoice->number.' : '.($log->error ?? 'échec SMTP');
                    } else {
                        $result['sent']++;
                    }
                } catch (\Throwable $e) {
                    $result['errors'][] = $invoice->number.' : '.$e->getMessage();
                }
            }
        }

        return $result;
    }

    private function assertInvoice(Company $company, CommercialDocument $invoice): void
    {
        if ($invoice->type !== 'invoice' || $invoice->company?->id !== $company->id) {
            throw new \DomainException('Facture invalide pour cette société.');
        }
        if (!$invoice->thirdParty) {
            throw new \DomainException('La facture n’a pas de client.');
        }
    }

    /** @return array{name: string, mime: string, content: string} */
    private function invoicePdf(CommercialDocument $invoice): array
    {
        $settlement = $this->invoices->getSettlement($invoice);
        $deliveries = [];
        foreach ($invoice->lines as $line) {
            $sourceDocument = $line->sourceLine?->document;
            if ($sourceDocument && $sourceDocument->type === 'delivery') {
                $deliveries[$sourceDocument->id] = $sourceDocument;
            }
        }
        $imputedCredits = $this->em->getRepository(CommercialDocument::class)->findBy(
            ['imputedInvoice' => $invoice, 'type' => 'credit_note'],
            ['issueDate' => 'ASC', 'id' => 'ASC']
        );
        $content = $this->pdf->renderDocument($invoice, $settlement, [
            'sourceDeliveries' => array_values($deliveries),
            'imputedCredits' => $imputedCredits,
        ]);
        $safe = preg_replace('/[^A-Za-z0-9\-_]/', '_', $invoice->number) ?: 'facture';

        return ['name' => $safe.'.pdf', 'mime' => 'application/pdf', 'content' => $content];
    }

    private function money(Company $company, float $amount): string
    {
        return number_format($amount, AmountService::decimalsFor($company), ',', "\u{202F}");
    }

    private function date(\DateTimeImmutable $date): string
    {
        return $date->format('d/m/Y');
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
