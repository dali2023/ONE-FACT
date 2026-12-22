<?php

namespace App\Service;

use App\Entity\BankStatementLine;
use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\Payment;
use App\Entity\PaymentAllocation;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class PaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly InvoiceService $invoices,
        private readonly AuditService $audit,
        private readonly WebhookService $webhooks,
    ) {
    }

    /**
     * Enregistre un règlement client et l'affecte aux factures ouvertes et/ou aux bons de livraison validés non facturés.
     *
     * @param array<string, mixed> $data
     * @param array<int|string, mixed> $allocations documentId => montant
     */
    public function recordPayment(Company $company, ThirdParty $thirdParty, User $user, array $data, array $allocations): Payment
    {
        if (!$thirdParty->isCustomer()) {
            throw new \DomainException('Un règlement client doit être rattaché à un client.');
        }
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $tolerance = AmountService::tolerance($company);
        $amount = AmountService::round((float) str_replace(',', '.', (string) ($data['amount'] ?? 0)), $decimals, $mode);
        if ($amount <= 0) {
            throw new \DomainException('Le montant du règlement doit être supérieur à zéro.');
        }
        $method = (string) ($data['method'] ?? 'virement');
        if (!isset(Payment::METHODS[$method])) {
            throw new \DomainException('Mode de règlement invalide.');
        }
        $date = $this->parseDate($data['date'] ?? null) ?? new \DateTimeImmutable('today');

        $cleanAllocations = $this->validateAllocations($company, $thirdParty, $allocations, $amount, $tolerance);
        $totalAllocated = array_sum(array_map(fn (array $row) => $row[1], $cleanAllocations));

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $payment = new Payment();
            $payment->company = $company;
            $payment->thirdParty = $thirdParty;
            $payment->date = $date;
            $payment->method = $method;
            if (!empty($data['bank_account_id'])) {
                $bank = $this->em->getRepository(\App\Entity\BankAccount::class)->findOneBy(['id' => (int) $data['bank_account_id'], 'company' => $company]);
                $payment->bankAccount = $bank;
            }
            $payment->reference = $this->clean($data['reference'] ?? null);
            $payment->amount = AmountService::toStorageString($company, $amount);
            $payment->notes = $this->clean($data['notes'] ?? null);
            $payment->status = 'posted';
            $payment->createdBy = $user;
            $payment->number = $this->numbers->generate($company, 'payment', $date);
            $this->em->persist($payment);

            $this->applyAllocations($payment, $company, $cleanAllocations);
            $this->em->flush();
            $this->refreshInvoices($payment);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $allocationNumbers = array_map(fn (array $row) => $row[0]->number, $cleanAllocations);
        $formattedAmount = number_format($amount, $decimals, ',', "\u{202F}");
        $this->audit->log('payment', 'payment', $payment->id, sprintf('Règlement %s enregistré : %s %s (%s)', $payment->number, $formattedAmount, $company->currency, $payment->getMethodLabel()), [
            'third_party' => $thirdParty->name,
            'amount' => $amount,
            'allocated' => $totalAllocated,
            'invoices' => $allocationNumbers,
            'documents' => array_map(fn (array $row) => ['id' => $row[0]->id, 'type' => $row[0]->type, 'number' => $row[0]->number, 'amount' => $row[1]], $cleanAllocations),
        ]);
        $this->webhooks->dispatchEvent($company, 'payment.created', $this->paymentPayload($payment));

        return $payment;
    }

    /**
     * Modifie un règlement (date, mode, référence, notes, montant) et éventuellement ses affectations.
     *
     * @param array<string, mixed> $data
     * @param array<int|string, mixed>|null $allocations null = conserver les affectations actuelles
     */
    public function updatePayment(Payment $payment, array $data, User $user, ?array $allocations = null): Payment
    {
        if ($payment->isCancelled()) {
            throw new \DomainException('Un règlement annulé ne peut plus être modifié.');
        }
        $company = $payment->company;
        $thirdParty = $payment->thirdParty;
        if (!$company || !$thirdParty) {
            throw new \DomainException('Règlement incomplet.');
        }
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $tolerance = AmountService::tolerance($company);

        $method = (string) ($data['method'] ?? $payment->method);
        if (!isset(Payment::METHODS[$method])) {
            throw new \DomainException('Mode de règlement invalide.');
        }
        $date = $this->parseDate($data['date'] ?? null) ?? $payment->date;
        $amount = array_key_exists('amount', $data)
            ? AmountService::round((float) str_replace(',', '.', (string) $data['amount']), $decimals, $mode)
            : (float) $payment->amount;
        if ($amount <= 0) {
            throw new \DomainException('Le montant du règlement doit être supérieur à zéro.');
        }
        $refunded = (float) $payment->refundedAmount;
        if ($amount + $tolerance < $refunded) {
            throw new \DomainException(sprintf('Le montant ne peut pas être inférieur aux remboursements déjà effectués (%s).', number_format($refunded, $decimals, ',', "\u{202F}")));
        }

        $cleanAllocations = null;
        if ($allocations !== null) {
            $cleanAllocations = $this->validateAllocations($company, $thirdParty, $allocations, $amount, $tolerance, $payment);
            $totalAllocated = array_sum(array_map(fn (array $row) => $row[1], $cleanAllocations));
            if ($totalAllocated > $amount - $refunded + $tolerance) {
                throw new \DomainException('Le total affecté dépasse le montant net du règlement.');
            }
        } elseif ($payment->getAllocatedAmount() > $amount - $refunded + $tolerance) {
            throw new \DomainException('Le nouveau montant est inférieur au total déjà affecté et remboursé.');
        }

        $oldAffected = $this->affectedInvoices($payment);
        $oldAmount = (float) $payment->amount;
        $oldMethod = $payment->method;
        $oldDate = $payment->date;

        $payment->method = $method;
        $payment->date = $date;
        $payment->reference = array_key_exists('reference', $data) ? $this->clean($data['reference']) : $payment->reference;
        $payment->notes = array_key_exists('notes', $data) ? $this->clean($data['notes']) : $payment->notes;
        $payment->bankReference = array_key_exists('bank_reference', $data) ? $this->clean($data['bank_reference']) : $payment->bankReference;
        $payment->amount = AmountService::toStorageString($company, $amount);
        if ($amount <= $tolerance && $refunded > 0) {
            $payment->status = 'refunded';
        } elseif ($payment->status === 'refunded' && $payment->getNetAmount() > $tolerance) {
            $payment->status = 'posted';
        }

        if ($cleanAllocations !== null) {
            foreach ($payment->allocations->toArray() as $existing) {
                $payment->allocations->removeElement($existing);
                $this->em->remove($existing);
            }
            $payment->allocations->clear();
            $this->em->flush();
            $this->applyAllocations($payment, $company, $cleanAllocations);
        }
        $this->em->flush();

        $affected = $oldAffected + $this->affectedInvoices($payment);
        foreach ($affected as $invoice) {
            $this->invoices->refreshInvoiceStatus($invoice);
        }
        $this->em->flush();

        $changes = [];
        if (abs($oldAmount - $amount) > 0.00001) {
            $changes[] = sprintf('montant %s → %s', number_format($oldAmount, $decimals, ',', "\u{202F}"), number_format($amount, $decimals, ',', "\u{202F}"));
        }
        if ($oldMethod !== $method) {
            $changes[] = sprintf('mode %s → %s', Payment::METHODS[$oldMethod] ?? $oldMethod, Payment::METHODS[$method]);
        }
        if ($oldDate->format('Y-m-d') !== $date->format('Y-m-d')) {
            $changes[] = sprintf('date %s → %s', $oldDate->format('d/m/Y'), $date->format('d/m/Y'));
        }
        if ($cleanAllocations !== null) {
            $changes[] = 'affectations modifiées';
        }
        $this->audit->log('update', 'payment', $payment->id, sprintf('Règlement %s modifié%s', $payment->number, $changes ? ' : '.implode(', ', $changes) : ''), [
            'before' => ['amount' => $oldAmount, 'method' => $oldMethod, 'date' => $oldDate->format('Y-m-d')],
            'after' => ['amount' => $amount, 'method' => $method, 'date' => $date->format('Y-m-d'), 'allocated' => $payment->getAllocatedAmount()],
            'reason' => $this->clean($data['edit_reason'] ?? null),
        ]);
        $this->webhooks->dispatchEvent($company, 'payment.updated', $this->paymentPayload($payment));

        return $payment;
    }

    /**
     * Annule un règlement : supprime ses affectations et recalcule les soldes des factures.
     */
    public function cancelPayment(Payment $payment, User $user, string $reason): Payment
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Un motif d’annulation est obligatoire.');
        }
        if ($payment->isCancelled()) {
            throw new \DomainException('Ce règlement est déjà annulé.');
        }
        if ($payment->reconciled) {
            throw new \DomainException('Dé-rapprochez le règlement bancaire avant de l’annuler.');
        }
        if ((float) $payment->refundedAmount > 0.0005) {
            throw new \DomainException('Ce règlement a déjà fait l’objet d’un remboursement : il ne peut plus être annulé (l’argent rendu au client doit rester tracé).');
        }
        $company = $payment->company;
        $affected = $this->affectedInvoices($payment);
        $allocationTotal = $payment->getAllocatedAmount();

        $payment->status = 'cancelled';
        $payment->cancelledAt = new \DateTimeImmutable();
        $payment->cancelledBy = $user;
        $payment->cancelReason = mb_substr($reason, 0, 255);
        foreach ($payment->allocations->toArray() as $allocation) {
            $payment->allocations->removeElement($allocation);
            $this->em->remove($allocation);
        }
        $this->em->flush();
        foreach ($affected as $invoice) {
            $this->invoices->refreshInvoiceStatus($invoice);
        }
        $this->em->flush();

        $this->audit->log('cancel', 'payment', $payment->id, sprintf('Règlement %s annulé — %s', $payment->number, $reason), [
            'amount' => (float) $payment->amount,
            'deallocated' => $allocationTotal,
            'reason' => $reason,
        ]);
        if ($company) {
            $this->webhooks->dispatchEvent($company, 'payment.cancelled', $this->paymentPayload($payment));
        }

        return $payment;
    }

    /**
     * Rembourse tout ou partie du montant non affecté d'un règlement.
     */
    public function refundPayment(Payment $payment, User $user, string|float $rawAmount, string $reason): Payment
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Un motif de remboursement est obligatoire.');
        }
        if ($payment->isCancelled()) {
            throw new \DomainException('Un règlement annulé ne peut pas être remboursé.');
        }
        $company = $payment->company;
        if (!$company) {
            throw new \DomainException('Société du règlement introuvable.');
        }
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $tolerance = AmountService::tolerance($company);
        $amount = AmountService::round((float) str_replace(',', '.', (string) $rawAmount), $decimals, $mode);
        if ($amount <= 0) {
            throw new \DomainException('Le montant à rembourser doit être supérieur à zéro.');
        }
        $unallocated = $payment->getUnallocatedAmount();
        if ($amount > $unallocated + $tolerance) {
            throw new \DomainException(sprintf('Le remboursement ne peut porter que sur le montant non affecté (%s %s).', number_format($unallocated, $decimals, ',', "\u{202F}"), $company->currency));
        }
        $alreadyRefunded = (float) $payment->refundedAmount;
        $newRefunded = AmountService::round(min((float) $payment->amount, $alreadyRefunded + $amount), $decimals, $mode);

        $payment->refundedAmount = AmountService::toStorageString($company, $newRefunded);
        $payment->refundReason = mb_substr($reason, 0, 255);
        $payment->refundedAt = new \DateTimeImmutable();
        $payment->refundedBy = $user;
        if ($payment->getNetAmount() <= $tolerance) {
            $payment->status = 'refunded';
        }
        $this->em->flush();

        $this->audit->log('refund', 'payment', $payment->id, sprintf('Remboursement de %s %s sur le règlement %s — %s', number_format($amount, $decimals, ',', "\u{202F}"), $company->currency, $payment->number, $reason), [
            'refunded' => $newRefunded,
            'amount' => $amount,
            'reason' => $reason,
        ]);
        $this->webhooks->dispatchEvent($company, 'payment.refunded', $this->paymentPayload($payment));

        return $payment;
    }

    public function reconcilePayment(Payment $payment, User $user, bool $reconciled = true, ?string $bankReference = null): Payment
    {
        if ($payment->isCancelled()) {
            throw new \DomainException('Un règlement annulé ne peut pas être rapproché.');
        }
        $payment->reconciled = $reconciled;
        $payment->reconciledAt = $reconciled ? new \DateTimeImmutable() : null;
        $payment->reconciledBy = $reconciled ? $user : null;
        if ($bankReference !== null) {
            $payment->bankReference = $this->clean($bankReference);
        }
        $this->em->flush();
        $this->audit->log($reconciled ? 'reconcile' : 'unreconcile', 'payment', $payment->id, sprintf('Règlement %s %s%s', $payment->number, $reconciled ? 'rapproché au relevé bancaire' : 'dé-rapproché', $payment->bankReference ? ' — '.$payment->bankReference : ''), [
            'bank_reference' => $payment->bankReference,
        ]);
        if ($payment->company) {
            $this->webhooks->dispatchEvent($payment->company, 'payment.reconciled', $this->paymentPayload($payment));
        }

        return $payment;
    }

    /**
     * Rapproche une ligne de relevé d'un règlement (ou les dé-rapproche si $payment vaut null).
     */
    public function matchStatementLine(BankStatementLine $line, ?Payment $payment, User $user): void
    {
        $company = $line->company;
        if ($payment !== null && $payment->company?->id !== $company?->id) {
            throw new \DomainException('Le règlement et la ligne de relevé n’appartiennent pas à la même société.');
        }
        if ($payment !== null && $payment->isCancelled()) {
            throw new \DomainException('Impossible de rapprocher un règlement annulé.');
        }
        if ($payment !== null) {
            $tolerance = AmountService::tolerance($company);
            if (abs((float) $line->amount - $payment->getNetAmount()) > $tolerance) {
                throw new \DomainException(sprintf('Montants différents : relevé %s, règlement %s.', number_format((float) $line->amount, AmountService::decimalsFor($company), ',', "\u{202F}"), number_format($payment->getNetAmount(), AmountService::decimalsFor($company), ',', "\u{202F}")));
            }
        }
        $previous = $line->matchedPayment;
        if ($previous && $previous->id !== $payment?->id) {
            $this->detachPaymentFromLine($previous, $line, $user);
        }
        $line->matchedPayment = $payment;
        $line->matchedAt = $payment ? new \DateTimeImmutable() : null;
        if ($payment) {
            $this->reconcilePayment($payment, $user, true, $line->reference ?: $payment->bankReference);
        } else {
            $line->matchedAt = null;
            $this->em->flush();
            $this->audit->log('unreconcile', 'bank_statement_line', $line->id, sprintf('Ligne de relevé « %s » dé-rapprochée', $line->label));
        }
    }

    private function detachPaymentFromLine(Payment $payment, BankStatementLine $line, User $user): void
    {
        $others = $this->em->getRepository(BankStatementLine::class)->findBy(['matchedPayment' => $payment]);
        $remaining = 0;
        foreach ($others as $other) {
            if ($other->id !== $line->id) {
                $remaining++;
            }
        }
        if ($remaining === 0) {
            $this->reconcilePayment($payment, $user, false);
        }
    }

    /**
     * Importe un relevé bancaire CSV (séparateur ; ou ,) : date;libellé;montant;référence.
     * Rapproche automatiquement les règlements de même montant (référence ou date proche).
     *
     * @return array{imported: int, matched: int, skipped: int, lines: list<BankStatementLine>}
     */
    public function importBankStatement(Company $company, User $user, string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $rows = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $tolerance = AmountService::tolerance($company);
        $imported = 0;
        $matched = 0;
        $skipped = 0;
        $lines = [];

        foreach ($rows as $index => $row) {
            $row = trim($row);
            if ($row === '') {
                continue;
            }
            $delimiter = substr_count($row, ';') >= substr_count($row, ',') ? ';' : ',';
            $cols = array_map('trim', str_getcsv($row, $delimiter));
            if ($index === 0 && $this->looksLikeHeader($cols)) {
                continue;
            }
            if (count($cols) < 3) {
                $skipped++;
                continue;
            }
            $date = $this->parseDate(str_replace('/', '-', $this->normalizeDate($cols[0])));
            $label = mb_substr($cols[1], 0, 255);
            $amountRaw = str_replace(["\u{00A0}", "\u{202F}", ' '], '', $cols[2]);
            $amountRaw = str_replace(',', '.', $amountRaw);
            if (!is_numeric($amountRaw)) {
                $skipped++;
                continue;
            }
            $amount = AmountService::round((float) $amountRaw, $decimals, $mode);
            if ($amount == 0.0) {
                $skipped++;
                continue;
            }
            $reference = isset($cols[3]) && trim($cols[3]) !== '' ? mb_substr(trim($cols[3]), 0, 120) : null;

            $line = new BankStatementLine();
            $line->company = $company;
            $line->date = $date ?? new \DateTimeImmutable('today');
            $line->label = $label !== '' ? $label : 'Ligne de relevé';
            $line->amount = AmountService::toStorageString($company, $amount);
            $line->reference = $reference;
            $line->importedBy = $user;
            $this->em->persist($line);
            $imported++;
            $lines[] = $line;
        }

        $this->em->flush();

        foreach ($lines as $line) {
            if ($line->amount <= 0) {
                continue;
            }
            $payment = $this->findAutoMatchCandidate($line, $company, $tolerance);
            if ($payment) {
                $this->matchStatementLine($line, $payment, $user);
                $matched++;
            }
        }
        $this->em->flush();
        $this->audit->log('import', 'bank_statement', null, sprintf('Relevé bancaire importé : %d ligne(s), %d rapprochée(s) automatiquement', $imported, $matched), [
            'imported' => $imported,
            'matched' => $matched,
            'skipped' => $skipped,
        ], $user, $company);

        return ['imported' => $imported, 'matched' => $matched, 'skipped' => $skipped, 'lines' => $lines];
    }

    private function findAutoMatchCandidate(BankStatementLine $line, Company $company, float $tolerance): ?Payment
    {
        $amount = AmountService::round((float) $line->amount, AmountService::decimalsFor($company), AmountService::modeFor($company));
        /** @var list<Payment> $candidates */
        $candidates = $this->em->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->andWhere('p.company = :company')
            ->andWhere('p.status != :cancelled')
            ->andWhere('p.reconciled = false')
            ->setParameter('company', $company)
            ->setParameter('cancelled', 'cancelled')
            ->orderBy('p.date', 'ASC')
            ->getQuery()
            ->getResult();
        $best = null;
        $bestScore = \PHP_INT_MAX;
        $ref = mb_strtolower(trim((string) $line->reference));
        foreach ($candidates as $payment) {
            $net = $payment->getNetAmount();
            if (abs($net - $amount) > $tolerance) {
                continue;
            }
            $score = abs($payment->date->getTimestamp() - $line->date->getTimestamp()) / 86400;
            $haystack = mb_strtolower(($payment->reference ?? '').' '.$payment->number);
            $refMatches = $ref !== '' && str_contains($haystack, $ref);
            if ($refMatches) {
                $score -= 100;
            }
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $payment;
            }
        }

        return $best;
    }

    private function looksLikeHeader(array $cols): bool
    {
        $first = mb_strtolower((string) ($cols[0] ?? ''));
        $second = mb_strtolower((string) ($cols[1] ?? ''));

        return !preg_match('/\d/', $first) && (
            str_contains($first, 'date')
            || str_contains($second, 'libell')
            || str_contains($second, 'label')
            || str_contains($second, 'description')
        );
    }

    private function normalizeDate(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $raw, $m)) {
            return $m[3].'-'.$m[2].'-'.$m[1];
        }
        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $raw, $m)) {
            return $m[3].'-'.$m[2].'-'.$m[1];
        }

        return $raw;
    }

    /**
     * @param array<int|string, mixed> $allocations
     * @return list<array{0: CommercialDocument, 1: float}>
     */
    private function validateAllocations(Company $company, ThirdParty $thirdParty, array $allocations, float $amount, float $tolerance, ?Payment $ignorePayment = null): array
    {
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $clean = [];
        $total = 0.0;
        foreach ($allocations as $documentId => $rawAmount) {
            $allocated = AmountService::round((float) str_replace(',', '.', (string) $rawAmount), $decimals, $mode);
            if ($allocated <= 0) {
                continue;
            }
            $document = $this->em->getRepository(CommercialDocument::class)->find((int) $documentId);
            if (!$document || $document->company?->id !== $company->id || $document->thirdParty?->id !== $thirdParty->id) {
                throw new \DomainException('Document d’affectation invalide.');
            }
            // Capacité du document, hors affectations éventuelles du règlement en cours de modification.
            $ownExisting = 0.0;
            if ($ignorePayment !== null) {
                foreach ($ignorePayment->allocations as $existing) {
                    if ($existing->document?->id === $document->id) {
                        $ownExisting += (float) $existing->amount;
                    }
                }
                $ownExisting = AmountService::round($ownExisting, $decimals, $mode);
            }
            if ($document->type === 'invoice') {
                if (!in_array($document->status, ['validated', 'partially_paid'], true)) {
                    if (!($ignorePayment !== null && $document->status === 'paid' && $ownExisting > 0)) {
                        throw new \DomainException(sprintf('La facture %s n’est pas ouverte à l’encaissement.', $document->number));
                    }
                }
                $available = AmountService::round($this->invoices->getBalance($document) + $ownExisting, $decimals, $mode);
                if ($available <= $tolerance) {
                    throw new \DomainException(sprintf('La facture %s est déjà soldée.', $document->number));
                }
                if ($allocated > $available + $tolerance) {
                    throw new \DomainException(sprintf('La facture %s : le montant affecté dépasse son solde de %s %s.', $document->number, AmountService::toInputString($company, max(0, $available - $allocated)), $company->currency));
                }
            } elseif ($document->type === 'delivery') {
                if ($document->status !== 'validated') {
                    throw new \DomainException(sprintf('Le bon de livraison %s doit être validé pour être encaissé.', $document->number));
                }
                $available = AmountService::round($this->invoices->getDeliveryPayableAmount($document) + $ownExisting, $decimals, $mode);
                if ($available <= $tolerance) {
                    throw new \DomainException(sprintf('Le bon de livraison %s n’est plus encaissable : il est déjà facturé ou intégralement réglé.', $document->number));
                }
                if ($allocated > $available + $tolerance) {
                    throw new \DomainException(sprintf('Le bon de livraison %s dépasse son reste à encaisser (%.'.$decimals.'f).', $document->number, $available));
                }
            } else {
                throw new \DomainException('Un règlement ne peut être affecté qu’à une facture ou à un bon de livraison validé.');
            }
            $clean[] = [$document, $allocated];
            $total += $allocated;
        }
        if ($total > $amount + $tolerance) {
            throw new \DomainException('Le total affecté ne peut pas dépasser le montant du règlement.');
        }

        return $clean;
    }

    /**
     * @param list<array{0: CommercialDocument, 1: float}> $cleanAllocations
     */
    private function applyAllocations(Payment $payment, Company $company, array $cleanAllocations): void
    {
        foreach ($cleanAllocations as [$document, $allocated]) {
            $allocation = new PaymentAllocation();
            $allocation->document = $document;
            $allocation->amount = AmountService::toStorageString($company, $allocated);
            $payment->addAllocation($allocation);
            $this->em->persist($allocation);
        }
    }

    /** @return array<int, CommercialDocument> */
    private function affectedInvoices(Payment $payment): array
    {
        $invoices = [];
        foreach ($payment->allocations as $allocation) {
            if ($allocation->document && $allocation->document->type === 'invoice') {
                $invoices[$allocation->document->id] = $allocation->document;
            }
        }

        return $invoices;
    }

    private function refreshInvoices(Payment $payment): void
    {
        foreach ($this->affectedInvoices($payment) as $invoice) {
            $this->invoices->refreshInvoiceStatus($invoice);
        }
    }

    /** @return array<string, mixed> */
    private function paymentPayload(Payment $payment): array
    {
        $decimals = AmountService::decimalsFor($payment->company);

        return [
            'id' => $payment->id,
            'number' => $payment->number,
            'status' => $payment->status,
            'method' => $payment->method,
            'date' => $payment->date->format('Y-m-d'),
            'reference' => $payment->reference,
            'amount' => number_format((float) $payment->amount, $decimals, '.', ''),
            'refunded_amount' => number_format((float) $payment->refundedAmount, $decimals, '.', ''),
            'net_amount' => number_format($payment->getNetAmount(), $decimals, '.', ''),
            'allocated_amount' => number_format($payment->getAllocatedAmount(), $decimals, '.', ''),
            'unallocated_amount' => number_format($payment->getUnallocatedAmount(), $decimals, '.', ''),
            'reconciled' => $payment->reconciled,
            'bank_reference' => $payment->bankReference,
            'third_party' => $payment->thirdParty ? ['id' => $payment->thirdParty->id, 'name' => $payment->thirdParty->name] : null,
            'allocations' => array_map(fn (PaymentAllocation $a) => [
                'document_id' => $a->document?->id,
                'document_number' => $a->document?->number,
                'document_type' => $a->document?->type,
                'amount' => number_format((float) $a->amount, $decimals, '.', ''),
            ], $payment->allocations->toArray()),
        ];
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if (!$value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable ? $date : new \DateTimeImmutable($value);
    }

    private function clean(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
