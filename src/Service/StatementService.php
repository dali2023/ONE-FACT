<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Payment;
use App\Entity\SupplierInvoice;
use App\Entity\ThirdParty;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Relevé de compte d'un client ou d'un fournisseur : solde d'ouverture, mouvements de la période avec solde courant,
 * puis échéances ouvertes. Convention : « débit » augmente ce que le tiers doit à l'entreprise (client) ou réduit ce
 * que l'entreprise lui doit (fournisseur) ; le solde est toujours exprimé comme montant restant dû par le côté concerné.
 */
class StatementService
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly InvoiceService $invoices)
    {
    }

    /**
     * @return array{kind: string, from: \DateTimeImmutable|null, to: \DateTimeImmutable, opening: float, rows: list<array<string, mixed>>, debit: float, credit: float, closing: float, open: list<array<string, mixed>>, aging: array<string, float>}
     */
    public function build(ThirdParty $tp, ?\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $events = $tp->type === 'supplier' ? $this->supplierEvents($tp) : $this->customerEvents($tp);
        usort($events, static fn (array $a, array $b) => [$a['date']->format('Y-m-d'), $a['order'], $a['ref']] <=> [$b['date']->format('Y-m-d'), $b['order'], $b['ref']]);

        $decimals = AmountService::decimalsFor($tp->company);
        $opening = 0.0;
        $rows = [];
        $debit = 0.0;
        $credit = 0.0;
        foreach ($events as $e) {
            if ($e['date'] > $to) {
                continue;
            }
            $delta = $e['debit'] - $e['credit'];
            if ($from !== null && $e['date'] < $from) {
                $opening += $tp->type === 'supplier' ? -$delta : $delta;
                continue;
            }
            $rows[] = $e;
            $debit += $e['debit'];
            $credit += $e['credit'];
        }
        $sign = $tp->type === 'supplier' ? -1.0 : 1.0;
        $running = round($opening, $decimals);
        foreach ($rows as &$r) {
            $running = round($running + $sign * ($r['debit'] - $r['credit']), $decimals);
            $r['balance'] = $running;
        }
        unset($r);

        [$open, $aging] = $tp->type === 'supplier' ? $this->supplierOpen($tp, $to) : $this->customerOpen($tp);

        return [
            'kind' => $tp->type === 'supplier' ? 'supplier' : 'customer',
            'from' => $from, 'to' => $to, 'opening' => round($opening, $decimals), 'rows' => $rows,
            'debit' => round($debit, $decimals), 'credit' => round($credit, $decimals), 'closing' => $running, 'open' => $open, 'aging' => $aging,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function customerEvents(ThirdParty $tp): array
    {
        $events = [];
        /** @var list<CommercialDocument> $docs */
        $docs = $this->em->createQueryBuilder()->select('d')->from(CommercialDocument::class, 'd')
            ->andWhere('d.thirdParty = :tp')->andWhere('d.type IN (:t)')->andWhere('d.status IN (:s)')
            ->setParameter('tp', $tp)->setParameter('t', ['invoice', 'credit_note'])->setParameter('s', ['validated', 'partially_paid', 'paid'])
            ->getQuery()->getResult();
        foreach ($docs as $d) {
            $isInvoice = $d->type === 'invoice';
            $events[] = ['date' => $d->issueDate, 'order' => $isInvoice ? 1 : 2, 'ref' => $d->number, 'label' => $d->getTypeLabel(), 'detail' => $d->reference ?: '', 'debit' => $isInvoice ? (float) $d->total : 0.0, 'credit' => $isInvoice ? 0.0 : (float) $d->total];
            if ($isInvoice && ((float) $d->earlyDiscountAmount + (float) $d->depositsApplied) > 0.0005) {
                $events[] = ['date' => $d->issueDate, 'order' => 2, 'ref' => $d->number, 'label' => 'Acompte / escompte imputé', 'detail' => $d->number, 'debit' => 0.0, 'credit' => (float) $d->earlyDiscountAmount + (float) $d->depositsApplied];
            }
        }
        /** @var list<Payment> $payments */
        $payments = $this->em->getRepository(Payment::class)->findBy(['thirdParty' => $tp]);
        foreach ($payments as $p) {
            if ($p->isCancelled()) {
                continue;
            }
            $events[] = ['date' => $p->date, 'order' => 3, 'ref' => $p->number, 'label' => 'Règlement', 'detail' => trim($p->getMethodLabel().' '.($p->reference ?? '')), 'debit' => 0.0, 'credit' => (float) $p->amount];
            if ((float) $p->refundedAmount > 0.0005) {
                $events[] = ['date' => \DateTimeImmutable::createFromInterface($p->refundedAt ?? $p->date)->setTime(0, 0), 'order' => 4, 'ref' => $p->number, 'label' => 'Remboursement', 'detail' => (string) $p->refundReason, 'debit' => (float) $p->refundedAmount, 'credit' => 0.0];
            }
        }

        return $events;
    }

    /** @return list<array<string, mixed>> */
    private function supplierEvents(ThirdParty $tp): array
    {
        $events = [];
        /** @var list<SupplierInvoice> $invoices */
        $invoices = $this->em->getRepository(SupplierInvoice::class)->findBy(['supplier' => $tp]);
        foreach ($invoices as $i) {
            if (!in_array($i->status, ['approved', 'partially_paid', 'paid'], true)) {
                continue;
            }
            $events[] = ['date' => $i->invoiceDate, 'order' => 1, 'ref' => $i->number, 'label' => 'Facture fournisseur', 'detail' => $i->supplierReference, 'debit' => 0.0, 'credit' => (float) $i->total];
            if ((float) $i->creditedAmount > 0.0005) {
                $events[] = ['date' => $i->invoiceDate, 'order' => 2, 'ref' => $i->number, 'label' => 'Avoir fournisseur', 'detail' => $i->supplierReference, 'debit' => (float) $i->creditedAmount, 'credit' => 0.0];
            }
            if ((float) $i->paidAmount > 0.0005) {
                $d = $i->lastPaymentAt ? \DateTimeImmutable::createFromInterface($i->lastPaymentAt)->setTime(0, 0) : $i->invoiceDate;
                $events[] = ['date' => $d, 'order' => 3, 'ref' => $i->number, 'label' => 'Règlement', 'detail' => trim($i->supplierReference.' '.($i->paymentReference ?? '')), 'debit' => (float) $i->paidAmount, 'credit' => 0.0];
            }
        }

        return $events;
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, float>} */
    private function customerOpen(ThirdParty $tp): array
    {
        $open = [];
        $aging = ['current' => 0.0, 'd30' => 0.0, 'd60' => 0.0, 'd90' => 0.0];
        foreach ($this->invoices->getOpenInvoices($tp) as $inv) {
            $balance = $this->invoices->getBalance($inv);
            $days = $this->invoices->getDaysOverdue($inv);
            $open[] = ['number' => $inv->number, 'date' => $inv->issueDate, 'due' => $inv->dueDate, 'total' => (float) $inv->total, 'balance' => $balance, 'days' => $days];
            $aging[$this->bucket($days)] += $balance;
        }

        return [$open, $aging];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, float>} */
    private function supplierOpen(ThirdParty $tp, \DateTimeImmutable $at): array
    {
        $open = [];
        $aging = ['current' => 0.0, 'd30' => 0.0, 'd60' => 0.0, 'd90' => 0.0];
        foreach ($this->em->getRepository(SupplierInvoice::class)->findBy(['supplier' => $tp], ['invoiceDate' => 'ASC']) as $i) {
            if (!in_array($i->status, ['approved', 'partially_paid'], true) || $i->getBalance() <= 0.0005) {
                continue;
            }
            $days = $i->dueDate && $i->dueDate < $at ? (int) $i->dueDate->diff($at)->days : 0;
            $open[] = ['number' => $i->number.' ('.$i->supplierReference.')', 'date' => $i->invoiceDate, 'due' => $i->dueDate, 'total' => (float) $i->total, 'balance' => $i->getBalance(), 'days' => $days];
            $aging[$this->bucket($days)] += $i->getBalance();
        }

        return [$open, $aging];
    }

    private function bucket(int $days): string
    {
        return $days <= 0 ? 'current' : ($days <= 30 ? 'd30' : ($days <= 60 ? 'd60' : 'd90'));
    }
}
