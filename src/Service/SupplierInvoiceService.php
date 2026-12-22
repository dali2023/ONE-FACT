<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Product;
use App\Entity\SupplierInvoice;
use App\Entity\SupplierInvoiceEntry;
use App\Entity\SupplierInvoiceLine;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Factures fournisseurs et rapprochement 3 voies : commande ↔ réceptions validées ↔ facture.
 * Les écarts (quantité facturée > reçue non facturée, prix hors tolérance, ligne hors commande)
 * bloquent le « bon à payer » tant qu'un approbateur n'a pas accordé une dérogation motivée.
 */
class SupplierInvoiceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Quantité reçue (réceptions validées) pour une ligne de commande. */
    public function receivedQuantity(DocumentLine $orderLine): float
    {
        return (float) $this->em->createQueryBuilder()->select('COALESCE(SUM(l.quantity), 0)')
            ->from(DocumentLine::class, 'l')->join('l.document', 'd')
            ->andWhere('l.sourceLine = :line')->andWhere('d.type = :t')->andWhere('d.status = :s')
            ->setParameter('line', $orderLine)->setParameter('t', 'receipt')->setParameter('s', 'validated')
            ->getQuery()->getSingleScalarResult();
    }

    /** Quantité déjà facturée par d'autres factures fournisseurs non annulées. */
    public function invoicedQuantity(DocumentLine $orderLine, ?SupplierInvoice $except = null): float
    {
        $qb = $this->em->createQueryBuilder()->select('COALESCE(SUM(sl.quantity), 0)')
            ->from(SupplierInvoiceLine::class, 'sl')->join('sl.invoice', 'i')
            ->andWhere('sl.orderLine = :line')->andWhere("i.status != 'cancelled'")->setParameter('line', $orderLine);
        if ($except?->id) {
            $qb->andWhere('i.id != :me')->setParameter('me', $except->id);
        }

        return (float) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Lignes proposées pour facturer une commande : reçu − déjà facturé, au prix de la commande.
     *
     * @return list<array{order_line_id: int, product_id: ?int, designation: string, quantity: float, unit_price: float, tax_rate: float}>
     */
    public function proposedLines(CommercialDocument $order): array
    {
        $out = [];
        foreach ($order->lines as $line) {
            $qty = round($this->receivedQuantity($line) - $this->invoicedQuantity($line), 3);
            if ($qty > 0.0005) {
                $out[] = ['order_line_id' => $line->id, 'product_id' => $line->product?->id, 'designation' => $line->designation, 'quantity' => $qty, 'unit_price' => $this->orderNetPrice($line), 'tax_rate' => (float) $line->taxRate];
            }
        }

        return $out;
    }

    /** Prix unitaire HT net de remise de la ligne de commande. */
    public function orderNetPrice(DocumentLine $line): float
    {
        return round((float) $line->unitPrice * (1 - (float) $line->discountPercent / 100), 4);
    }

    /**
     * Crée ou met à jour une facture fournisseur (brouillon ou en arbitrage) et relance le rapprochement.
     *
     * @param array{supplier_reference?: string, invoice_date?: string, due_date?: string, notes?: ?string, order_id?: ?int, currency?: ?string} $data
     * @param list<array{order_line_id?: ?int, product_id?: ?int, designation?: string, quantity?: float, unit_price?: float, tax_rate?: float}> $lines
     */
    public function save(Company $company, User $user, ThirdParty $supplier, array $data, array $lines, ?SupplierInvoice $invoice = null): SupplierInvoice
    {
        if ($supplier->company?->id !== $company->id || $supplier->type !== 'supplier') {
            throw new \DomainException('Fournisseur invalide.');
        }
        if ($invoice && !$invoice->isEditable()) {
            throw new \DomainException('Cette facture n’est plus modifiable.');
        }
        $ref = trim((string) ($data['supplier_reference'] ?? ''));
        if ($ref === '') {
            throw new \DomainException('Le numéro de la facture du fournisseur est obligatoire.');
        }
        $duplicate = $this->em->getRepository(SupplierInvoice::class)->findOneBy(['company' => $company, 'supplier' => $supplier, 'supplierReference' => $ref]);
        if ($duplicate && $duplicate->id !== $invoice?->id) {
            throw new \DomainException(sprintf('Doublon : la facture « %s » de %s est déjà enregistrée (%s).', $ref, $supplier->name, $duplicate->number));
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['invoice_date'] ?? '')) ?: throw new \DomainException('Date de facture invalide.');
        $dueRaw = trim((string) ($data['due_date'] ?? ''));
        $due = $dueRaw !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $dueRaw) ?: throw new \DomainException('Date d’échéance invalide.')) : $date->modify('+'.max(0, (int) $supplier->paymentTerms).' days');
        $order = null;
        if (!empty($data['order_id'])) {
            $order = $this->em->getRepository(CommercialDocument::class)->find((int) $data['order_id']);
            if (!$order || $order->company?->id !== $company->id || $order->type !== 'purchase_order' || $order->thirdParty?->id !== $supplier->id) {
                throw new \DomainException('Commande fournisseur invalide pour ce fournisseur.');
            }
            if (!in_array($order->status, ['confirmed', 'partially_received', 'received'], true)) {
                throw new \DomainException('La commande doit être confirmée pour être rapprochée.');
            }
        }

        $clean = [];
        foreach ($lines as $l) {
            $qty = (float) ($l['quantity'] ?? 0);
            $price = (float) ($l['unit_price'] ?? 0);
            if ($qty <= 0 && $price <= 0 && trim((string) ($l['designation'] ?? '')) === '' && empty($l['order_line_id'])) {
                continue;
            }
            if ($qty <= 0) {
                throw new \DomainException('Chaque ligne doit avoir une quantité positive.');
            }
            if ($price < 0) {
                throw new \DomainException('Un prix unitaire ne peut pas être négatif.');
            }
            $clean[] = $l;
        }
        if (!$clean) {
            throw new \DomainException('Ajoutez au moins une ligne à la facture.');
        }

        $new = $invoice === null;
        $invoice ??= new SupplierInvoice();
        if ($new) {
            $invoice->company = $company;
            $invoice->createdBy = $user;
            $invoice->number = $this->numbers->generate($company, 'supplier_invoice');
        }
        $invoice->supplier = $supplier;
        $invoice->purchaseOrder = $order;
        $invoice->supplierReference = mb_substr($ref, 0, 60);
        $invoice->invoiceDate = $date;
        $invoice->dueDate = $due;
        $invoice->currency = $order?->currency ?? ($data['currency'] ?? $company->currency);
        $invoice->notes = ($n = trim((string) ($data['notes'] ?? ''))) !== '' ? mb_substr($n, 0, 2000) : null;

        $invoice->lines->clear();
        $sub = 0.0;
        $tax = 0.0;
        foreach ($clean as $l) {
            $line = new SupplierInvoiceLine();
            $line->invoice = $invoice;
            if (!empty($l['order_line_id'])) {
                $ol = $this->em->getRepository(DocumentLine::class)->find((int) $l['order_line_id']);
                if (!$order || !$ol || $ol->document?->id !== $order->id) {
                    throw new \DomainException('Ligne de commande invalide.');
                }
                $line->orderLine = $ol;
                $line->product = $ol->product;
            } elseif (!empty($l['product_id'])) {
                $p = $this->em->getRepository(Product::class)->find((int) $l['product_id']);
                $line->product = $p && $p->company?->id === $company->id ? $p : null;
            }
            $line->designation = mb_substr(trim((string) ($l['designation'] ?? '')) ?: ($line->product?->name ?? 'Ligne'), 0, 255);
            $qty = (float) $l['quantity'];
            $price = (float) ($l['unit_price'] ?? 0);
            $rate = max(0.0, min(100.0, (float) ($l['tax_rate'] ?? 0)));
            $ht = AmountService::roundForCompany($company, $qty * $price);
            $ttc = AmountService::roundForCompany($company, $ht * (1 + $rate / 100));
            $line->quantity = number_format($qty, 3, '.', '');
            $line->unitPrice = number_format($price, 3, '.', '');
            $line->taxRate = number_format($rate, 2, '.', '');
            $line->totalHt = number_format($ht, 3, '.', '');
            $line->totalTtc = number_format($ttc, 3, '.', '');
            $sub += $ht;
            $tax += $ttc - $ht;
            $invoice->lines->add($line);
        }
        $invoice->subtotal = number_format($sub, 3, '.', '');
        $invoice->taxTotal = number_format($tax, 3, '.', '');
        $invoice->total = number_format($sub + $tax, 3, '.', '');
        if ($invoice->status === 'to_review') {
            $invoice->status = 'draft'; // une modification annule l'arbitrage en cours
            $invoice->overrideReason = null;
        }
        if ($new) {
            $this->em->persist($invoice);
        }
        $this->match($invoice);
        $this->em->flush();
        $this->audit->log($new ? 'create' : 'update', 'supplier_invoice', $invoice->id, sprintf('Facture fournisseur %s (%s) %s — rapprochement : %s', $invoice->number, $invoice->supplierReference, $new ? 'enregistrée' : 'modifiée', $invoice->getMatchLabel()));

        return $invoice;
    }

    /** Rapprochement 3 voies ligne à ligne ; met à jour matchStatus et matchReport. */
    public function match(SupplierInvoice $invoice): void
    {
        $company = $invoice->company;
        $priceTol = (float) ($company?->matchPriceTolerance ?? 2);
        $qtyTol = (float) ($company?->matchQtyTolerance ?? 0);
        $report = [];

        if (!$invoice->purchaseOrder) {
            $invoice->matchStatus = 'no_order';
            $invoice->matchReport = [['line' => 0, 'level' => 'info', 'message' => 'Facture sans commande : aucun rapprochement possible (contrôle manuel).']];

            return;
        }
        $position = 0;
        $seen = [];
        foreach ($invoice->lines as $line) {
            ++$position;
            $ol = $line->orderLine;
            if (!$ol) {
                $report[] = ['line' => $position, 'level' => 'error', 'message' => sprintf('« %s » : ligne hors commande %s.', $line->designation, $invoice->purchaseOrder->number)];
                continue;
            }
            $seen[$ol->id] = ($seen[$ol->id] ?? 0.0) + (float) $line->quantity;
            $received = $this->receivedQuantity($ol);
            $before = $this->invoicedQuantity($ol, $invoice);
            $billable = $received - $before;
            $qty = $seen[$ol->id];
            if ($received <= 0.0005) {
                $report[] = ['line' => $position, 'level' => 'error', 'message' => sprintf('« %s » : aucune réception validée (commandé %s).', $line->designation, $this->n((float) $ol->quantity))];
            } elseif ($qty > $billable * (1 + $qtyTol / 100) + 0.0005) {
                $report[] = ['line' => $position, 'level' => 'error', 'message' => sprintf('« %s » : quantité facturée %s supérieure au reçu non encore facturé %s (reçu %s, déjà facturé %s).', $line->designation, $this->n($qty), $this->n(max(0, $billable)), $this->n($received), $this->n($before))];
            }
            $expected = $this->orderNetPrice($ol);
            $price = (float) $line->unitPrice;
            if ($expected > 0 && abs($price - $expected) / $expected * 100 > $priceTol + 0.00001) {
                $report[] = ['line' => $position, 'level' => 'error', 'message' => sprintf('« %s » : prix facturé %s ≠ prix commandé %s (%+.1f %%, tolérance %.1f %%).', $line->designation, $this->n($price, 3), $this->n($expected, 3), ($price - $expected) / $expected * 100, $priceTol)];
            } elseif ($expected <= 0 && $price > 0) {
                $report[] = ['line' => $position, 'level' => 'error', 'message' => sprintf('« %s » : facturé %s alors que la commande est à 0.', $line->designation, $this->n($price, 3))];
            }
        }
        $invoice->matchReport = $report ?: [['line' => 0, 'level' => 'ok', 'message' => 'Commande, réceptions et facture concordent.']];
        $invoice->matchStatus = array_filter($report, static fn (array $r) => $r['level'] === 'error') ? 'discrepancy' : 'matched';
    }

    public function rematch(SupplierInvoice $invoice, User $user): void
    {
        if (!$invoice->isEditable()) {
            throw new \DomainException('Cette facture n’est plus modifiable.');
        }
        $this->match($invoice);
        $this->em->flush();
    }

    /** Soumet la facture : « bon à payer » direct si conforme, sinon mise en arbitrage. */
    public function submit(SupplierInvoice $invoice, User $user): void
    {
        if ($invoice->status !== 'draft') {
            throw new \DomainException('Seule une facture brouillon peut être soumise.');
        }
        $this->match($invoice);
        if ($invoice->matchStatus === 'discrepancy') {
            $invoice->status = 'to_review';
            $this->em->flush();
            if ($invoice->company) {
                $this->notifications->notify(
                    $invoice->company, $this->notifications->usersWithRoles($invoice->company, ['admin', 'direction']), 'task',
                    sprintf('Facture fournisseur %s : écarts à arbitrer', $invoice->number),
                    sprintf('%s — %d écart(s) de rapprochement.', $invoice->supplier?->name, count(array_filter((array) $invoice->matchReport, static fn ($r) => $r['level'] === 'error'))),
                    '/achats/factures/'.$invoice->id, 'warning', 'sinv-review:'.$invoice->id, $user,
                );
            }
            $this->audit->log('update', 'supplier_invoice', $invoice->id, sprintf('Facture fournisseur %s mise en arbitrage (écarts de rapprochement)', $invoice->number));

            return;
        }
        $this->approve($invoice, $user, null);
    }

    /** Bon à payer. Avec écarts : dérogation motivée réservée à la direction / l'administration. */
    public function approve(SupplierInvoice $invoice, User $user, ?string $overrideReason): void
    {
        if (!in_array($invoice->status, ['draft', 'to_review'], true)) {
            throw new \DomainException('Cette facture ne peut plus être approuvée.');
        }
        $this->match($invoice);
        $override = $this->permissions->canOverrideControls($user);
        if ($invoice->matchStatus === 'discrepancy') {
            if (!$override) {
                throw new \DomainException('Des écarts de rapprochement subsistent : seule la direction peut accorder une dérogation.');
            }
            if (trim((string) $overrideReason) === '') {
                throw new \DomainException('Un motif de dérogation est obligatoire pour approuver malgré les écarts.');
            }
            $invoice->overrideReason = mb_substr(trim((string) $overrideReason), 0, 2000);
        } elseif ($invoice->createdBy?->id === $user->id && !$override && $invoice->matchStatus !== 'matched') {
            throw new \DomainException('Séparation des tâches : une autre personne doit valider une facture sans commande.');
        }
        $invoice->status = 'approved';
        $invoice->approvedBy = $user;
        $invoice->approvedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('validate', 'supplier_invoice', $invoice->id, sprintf('Facture fournisseur %s : bon à payer%s', $invoice->number, $invoice->overrideReason ? ' avec dérogation' : ''), ['override' => $invoice->overrideReason]);
        if ($invoice->createdBy && $invoice->company && $invoice->createdBy->id !== $user->id) {
            $this->notifications->notify($invoice->company, $invoice->createdBy, 'info', sprintf('Facture fournisseur %s : bon à payer', $invoice->number), $invoice->overrideReason, '/achats/factures/'.$invoice->id, 'success', 'sinv-approved:'.$invoice->id, $user);
        }
    }

    public function cancel(SupplierInvoice $invoice, User $user, string $reason): void
    {
        if (!in_array($invoice->status, ['draft', 'to_review', 'approved'], true) || (float) $invoice->paidAmount > 0 || (float) $invoice->creditedAmount > 0) {
            throw new \DomainException('Cette facture ne peut pas être annulée (déjà réglée, avoirée ou annulée).');
        }
        if (trim($reason) === '') {
            throw new \DomainException('Un motif d’annulation est obligatoire.');
        }
        $invoice->status = 'cancelled';
        $invoice->notes = trim(($invoice->notes ? $invoice->notes."\n" : '').'Annulée : '.mb_substr(trim($reason), 0, 500));
        $this->em->flush();
        $this->audit->log('cancel', 'supplier_invoice', $invoice->id, sprintf('Facture fournisseur %s annulée', $invoice->number), ['reason' => $reason]);
    }

    public function pay(SupplierInvoice $invoice, User $user, float $amount, ?string $reference, ?\DateTimeImmutable $date = null): void
    {
        if (!in_array($invoice->status, ['approved', 'partially_paid'], true)) {
            throw new \DomainException('Seule une facture au bon à payer peut être réglée.');
        }
        if ($amount <= 0 || $amount > $invoice->getBalance() + 0.0005) {
            throw new \DomainException(sprintf('Montant invalide : le solde à payer est de %.2f.', $invoice->getBalance()));
        }
        $invoice->paidAmount = number_format((float) $invoice->paidAmount + $amount, 3, '.', '');
        $invoice->lastPaymentAt = $date ?? new \DateTimeImmutable();
        $this->record($invoice, $user, SupplierInvoiceEntry::KIND_PAYMENT, $amount, $date, $reference, null);
        $invoice->paymentReference = $reference ? mb_substr($reference, 0, 80) : $invoice->paymentReference;
        $this->refreshPaymentStatus($invoice);
        $this->em->flush();
        $this->audit->log('payment', 'supplier_invoice', $invoice->id, sprintf('Règlement de %.2f sur la facture fournisseur %s', $amount, $invoice->number));
    }

    /** Avoir reçu du fournisseur : réduit le solde dû. Après paiement intégral, il crée une créance sur le fournisseur. */
    public function applyCredit(SupplierInvoice $invoice, User $user, float $amount, string $reason, ?string $reference = null, ?\DateTimeImmutable $date = null): void
    {
        if (!in_array($invoice->status, ['approved', 'partially_paid', 'paid'], true)) {
            throw new \DomainException('Un avoir ne peut être imputé que sur une facture au bon à payer ou réglée.');
        }
        if (trim($reason) === '') {
            throw new \DomainException('Un motif est obligatoire pour enregistrer un avoir fournisseur.');
        }
        $room = (float) $invoice->total - (float) $invoice->creditedAmount;
        if ($amount <= 0 || $amount > $room + 0.0005) {
            throw new \DomainException(sprintf('Montant d’avoir invalide : il ne peut dépasser %.2f (total de la facture moins les avoirs déjà reçus).', max(0.0, $room)));
        }
        $invoice->creditedAmount = number_format((float) $invoice->creditedAmount + $amount, 3, '.', '');
        $this->record($invoice, $user, SupplierInvoiceEntry::KIND_CREDIT, $amount, $date, $reference, $reason);
        $this->refreshPaymentStatus($invoice);
        $this->em->flush();
        $this->audit->log('update', 'supplier_invoice', $invoice->id, sprintf('Avoir fournisseur de %.2f imputé sur %s — %s', $amount, $invoice->number, trim($reason)), ['reference' => $reference, 'refund_due' => $invoice->getSupplierRefundDue()]);
    }

    /** Annule tout ou partie d'un règlement fournisseur (chèque rejeté, virement retourné, erreur de saisie). */
    public function reversePayment(SupplierInvoice $invoice, User $user, float $amount, string $reason, ?\DateTimeImmutable $date = null): void
    {
        if (trim($reason) === '') {
            throw new \DomainException('Un motif est obligatoire pour annuler un règlement.');
        }
        if (!in_array($invoice->status, ['partially_paid', 'paid'], true) || (float) $invoice->paidAmount <= 0) {
            throw new \DomainException('Aucun règlement à annuler sur cette facture.');
        }
        if ($amount <= 0 || $amount > (float) $invoice->paidAmount + 0.0005) {
            throw new \DomainException(sprintf('Montant invalide : %.2f ont été réglés.', (float) $invoice->paidAmount));
        }
        $invoice->paidAmount = number_format(max(0.0, (float) $invoice->paidAmount - $amount), 3, '.', '');
        $this->record($invoice, $user, SupplierInvoiceEntry::KIND_REVERSAL, $amount, $date, null, $reason);
        $this->refreshPaymentStatus($invoice);
        $this->em->flush();
        $this->audit->log('cancel', 'supplier_invoice', $invoice->id, sprintf('Règlement de %.2f annulé sur la facture fournisseur %s — %s', $amount, $invoice->number, trim($reason)));
    }

    private function record(SupplierInvoice $invoice, User $user, string $kind, float $amount, ?\DateTimeImmutable $date, ?string $reference, ?string $reason): void
    {
        $e = new SupplierInvoiceEntry();
        $e->invoice = $invoice;
        $e->kind = $kind;
        $e->amount = number_format($amount, 3, '.', '');
        $e->date = $date ? $date->setTime(0, 0) : new \DateTimeImmutable('today');
        $e->reference = $reference !== null && $reference !== '' ? mb_substr($reference, 0, 80) : null;
        $e->reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null;
        $e->createdBy = $user;
        $this->em->persist($e);
    }

    private function refreshPaymentStatus(SupplierInvoice $invoice): void
    {
        $settled = (float) $invoice->paidAmount + (float) $invoice->creditedAmount;
        $invoice->status = $invoice->getBalance() <= 0.0005 ? 'paid' : ($settled > 0.0005 ? 'partially_paid' : 'approved');
    }

    private function n(float $v, int $dec = 2): string
    {
        return rtrim(rtrim(number_format($v, $dec, ',', ' '), '0'), ',');
    }
}
