<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\PaymentAllocation;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

class InvoiceService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function getPaidAmount(CommercialDocument $invoice): float
    {
        $sum = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(a.amount), 0)')
            ->from(PaymentAllocation::class, 'a')
            ->andWhere('a.document = :invoice')
            ->setParameter('invoice', $invoice)
            ->getQuery()
            ->getSingleScalarResult();

        return AmountService::roundForCompany($invoice->company, (float) $sum);
    }

    /**
     * Avoirs validés imputés sur la facture. Un avoir est imputé sur sa facture
     * d'origine (imputedInvoice = parent) ou sur une facture regroupée.
     */
    public function getCreditedAmount(CommercialDocument $invoice): float
    {
        $sum = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(c.total), 0)')
            ->from(CommercialDocument::class, 'c')
            ->andWhere('c.type = :type')
            ->andWhere('c.status = :status')
            ->andWhere('c.imputedInvoice = :invoice OR (c.imputedInvoice IS NULL AND c.parent = :invoice)')
            ->setParameter('invoice', $invoice)
            ->setParameter('type', 'credit_note')
            ->setParameter('status', 'validated')
            ->getQuery()
            ->getSingleScalarResult();

        return AmountService::roundForCompany($invoice->company, (float) $sum + (float) $invoice->earlyDiscountAmount + (float) $invoice->depositsApplied);
    }

    public function getBalance(CommercialDocument $invoice): float
    {
        if ($invoice->type !== 'invoice') {
            return 0.0;
        }

        return AmountService::roundForCompany($invoice->company, max(0, (float) $invoice->total - $this->getCreditedAmount($invoice) - $this->getPaidAmount($invoice)));
    }

    /** @return array{paid: float, credited: float, balance: float, settled: bool} */
    public function getSettlement(CommercialDocument $invoice): array
    {
        $paid = $this->getPaidAmount($invoice);
        $credited = $this->getCreditedAmount($invoice);
        $balance = AmountService::roundForCompany($invoice->company, max(0, (float) $invoice->total - $credited - $paid));

        return [
            'paid' => $paid,
            'credited' => $credited,
            'balance' => $balance,
            'settled' => $balance <= AmountService::tolerance($invoice->company),
        ];
    }

    public function refreshInvoiceStatus(CommercialDocument $invoice): void
    {
        if ($invoice->type !== 'invoice' || !in_array($invoice->status, ['validated', 'partially_paid', 'paid'], true)) {
            return;
        }
        $settlement = $this->getSettlement($invoice);
        $receipts = $settlement['paid'] + $settlement['credited'];
        if ($settlement['settled']) {
            $invoice->status = 'paid';
        } elseif ($receipts > AmountService::tolerance($invoice->company)) {
            $invoice->status = 'partially_paid';
        } else {
            $invoice->status = 'validated';
        }
        $invoice->updatedAt = new \DateTimeImmutable();
        // L'échéance de référence = prochaine échéance non soldée (relances, retards et balance âgée en découlent).
        if (!$invoice->installments->isEmpty()) {
            foreach ($this->getSchedule($invoice) as $row) {
                if ($row['status'] !== 'paid') {
                    $invoice->dueDate = $row['installment']->dueDate;
                    break;
                }
            }
        }
    }

    /** Génère l'échéancier de la facture depuis sa condition de règlement (facture, sinon client). Retourne le nombre d'échéances. */
    public function generateInstallments(CommercialDocument $invoice): int
    {
        $term = $invoice->paymentTermTemplate ?? $invoice->thirdParty?->paymentTermTemplate;
        $invoice->installments->clear();
        $invoice->earlyDiscountPercent = '0.00';
        $invoice->earlyDiscountUntil = null;
        if ($term && $term->active && (float) $term->earlyDiscountPercent > 0 && $term->earlyDiscountDays >= 0) {
            $invoice->earlyDiscountPercent = $term->earlyDiscountPercent;
            $invoice->earlyDiscountUntil = $invoice->issueDate->modify('+'.$term->earlyDiscountDays.' days');
        }
        if (!$term || !$term->active || !$term->installments) {
            return 0;
        }
        $decimals = AmountService::decimalsFor($invoice->company);
        foreach ($term->schedule((float) $invoice->total, $invoice->issueDate, $decimals) as $i => $row) {
            $inst = new \App\Entity\InvoiceInstallment();
            $inst->invoice = $invoice;
            $inst->position = $i;
            $inst->dueDate = $row['date'];
            $inst->amount = number_format($row['amount'], 3, '.', '');
            $inst->percent = number_format($row['percent'], 2, '.', '');
            $inst->label = $row['label'] !== '' ? mb_substr($row['label'], 0, 80) : null;
            $invoice->installments->add($inst);
        }
        $invoice->dueDate = $invoice->installments->first()->dueDate;
        $invoice->paymentTerms = $term->installments[0]['days'] ?? $invoice->paymentTerms;

        return $invoice->installments->count();
    }

    /**
     * Échéancier avec imputation chronologique des règlements et avoirs.
     *
     * @return list<array{installment: \App\Entity\InvoiceInstallment, covered: float, remaining: float, status: string, daysOverdue: int}>
     */
    public function getSchedule(CommercialDocument $invoice): array
    {
        $available = $this->getPaidAmount($invoice) + $this->getCreditedAmount($invoice);
        $tol = AmountService::tolerance($invoice->company);
        $today = new \DateTimeImmutable('today');
        $rows = [];
        foreach ($invoice->installments as $inst) {
            $amount = (float) $inst->amount;
            $covered = min($amount, max(0.0, $available));
            $available -= $covered;
            $remaining = round($amount - $covered, 3);
            $overdue = $inst->dueDate < $today && $remaining > $tol;
            $rows[] = [
                'installment' => $inst,
                'covered' => round($covered, 3),
                'remaining' => $remaining,
                'status' => $remaining <= $tol ? 'paid' : ($overdue ? 'overdue' : ($covered > $tol ? 'partial' : 'pending')),
                'daysOverdue' => $overdue ? (int) $inst->dueDate->diff($today)->days : 0,
            ];
        }

        return $rows;
    }

    /** Escompte encore accordable à la date donnée (0 si hors délai, déjà accordé ou facture soldée). */
    public function getEarlyDiscountAvailable(CommercialDocument $invoice, ?\DateTimeImmutable $on = null): float
    {
        $on ??= new \DateTimeImmutable('today');
        if ($invoice->type !== 'invoice' || !in_array($invoice->status, ['validated', 'partially_paid'], true)
            || (float) $invoice->earlyDiscountPercent <= 0 || !$invoice->earlyDiscountUntil
            || $on > $invoice->earlyDiscountUntil || (float) $invoice->earlyDiscountAmount > 0) {
            return 0.0;
        }
        $balance = $this->getBalance($invoice);
        if ($balance <= AmountService::tolerance($invoice->company)) {
            return 0.0;
        }

        return min($balance, AmountService::roundForCompany($invoice->company, (float) $invoice->total * (float) $invoice->earlyDiscountPercent / 100));
    }

    /** Accorde l'escompte : il vient en déduction du solde (comme un avoir financier) ; le client règle le net. */
    public function grantEarlyDiscount(CommercialDocument $invoice, \DateTimeImmutable $paymentDate): float
    {
        $amount = $this->getEarlyDiscountAvailable($invoice, $paymentDate);
        if ($amount <= 0) {
            throw new \DomainException('Aucun escompte applicable : délai dépassé, déjà accordé, non prévu ou facture soldée.');
        }
        $invoice->earlyDiscountAmount = number_format($amount, 3, '.', '');
        $this->refreshInvoiceStatus($invoice);
        $this->em->flush();

        return $amount;
    }

    /**
     * Pénalités de retard à la date donnée : intérêts = solde échu × taux annuel × jours / 365, plus l'indemnité
     * forfaitaire de recouvrement dès qu'une échéance est échue. Avec échéancier, chaque échéance échue porte ses propres jours.
     *
     * @return array{interest: float, fee: float, total: float, days: int, base: float}
     */
    public function getLatePenalty(CommercialDocument $invoice, ?\DateTimeImmutable $on = null): array
    {
        $on ??= new \DateTimeImmutable('today');
        $company = $invoice->company;
        $rate = (float) ($company->latePenaltyRate ?? 0);
        $feeAmount = (float) ($company->recoveryFee ?? 0);
        $zero = ['interest' => 0.0, 'fee' => 0.0, 'total' => 0.0, 'days' => 0, 'base' => 0.0];
        if ($invoice->type !== 'invoice' || !in_array($invoice->status, ['validated', 'partially_paid'], true) || ($rate <= 0 && $feeAmount <= 0)) {
            return $zero;
        }
        $tol = AmountService::tolerance($company);
        $interest = 0.0;
        $maxDays = 0;
        $base = 0.0;
        if (!$invoice->installments->isEmpty()) {
            foreach ($this->getSchedule($invoice) as $row) {
                $days = (int) max(0, (int) $row['installment']->dueDate->diff($on)->format('%r%a'));
                if ($days > 0 && $row['remaining'] > $tol) {
                    $interest += $row['remaining'] * $rate / 100 * $days / 365;
                    $base += $row['remaining'];
                    $maxDays = max($maxDays, $days);
                }
            }
        } elseif ($invoice->dueDate && $this->getBalance($invoice) > $tol) {
            $maxDays = (int) max(0, (int) $invoice->dueDate->diff($on)->format('%r%a'));
            $base = $maxDays > 0 ? $this->getBalance($invoice) : 0.0;
            $interest = $base * $rate / 100 * $maxDays / 365;
        }
        if ($maxDays <= 0) {
            return $zero;
        }
        $interest = AmountService::roundForCompany($company, $interest);

        return ['interest' => $interest, 'fee' => $feeAmount, 'total' => AmountService::roundForCompany($company, $interest + $feeAmount), 'days' => $maxDays, 'base' => AmountService::roundForCompany($company, $base)];
    }

    public function getDaysOverdue(CommercialDocument $invoice): int
    {
        if (!$invoice->dueDate || in_array($invoice->status, ['paid', 'draft', 'cancelled'], true)) {
            return 0;
        }
        $today = new \DateTimeImmutable('today');
        if ($invoice->dueDate >= $today) {
            return 0;
        }

        return (int) $invoice->dueDate->diff($today)->days;
    }

    public function isOverdue(CommercialDocument $invoice): bool
    {
        return $invoice->type === 'invoice'
            && in_array($invoice->status, ['validated', 'partially_paid'], true)
            && $this->getDaysOverdue($invoice) > 0
            && $this->getBalance($invoice) > AmountService::tolerance($invoice->company);
    }

    /** @return list<CommercialDocument> */
    public function getOpenInvoices(ThirdParty $thirdParty): array
    {
        /** @var list<CommercialDocument> $invoices */
        $invoices = $this->em->getRepository(CommercialDocument::class)->findBy(
            ['thirdParty' => $thirdParty, 'type' => 'invoice', 'status' => ['validated', 'partially_paid']],
            ['dueDate' => 'ASC']
        );
        $open = [];
        foreach ($invoices as $invoice) {
            if ($this->getBalance($invoice) > AmountService::tolerance($invoice->company)) {
                $open[] = $invoice;
            }
        }

        return $open;
    }

    // ------------------------------------------------------------------
    // Bons de livraison : reste à facturer et encaissement par client
    // ------------------------------------------------------------------

    /** Quantité déjà facturée d'une ligne de BL (factures non annulées, brouillons inclus). */
    public function getInvoicedQuantity(DocumentLine $line): float
    {
        $sum = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(l.quantity), 0)')
            ->from(DocumentLine::class, 'l')
            ->join('l.document', 'd')
            ->andWhere('l.sourceLine = :line')
            ->andWhere('d.type = :type')
            ->andWhere('d.status != :cancelled')
            ->setParameter('line', $line)
            ->setParameter('type', 'invoice')
            ->setParameter('cancelled', 'cancelled')
            ->getQuery()
            ->getSingleScalarResult();

        return round((float) $sum, 3);
    }

    /** Valeur TTC du reliquat facturable d'une ligne de BL (mêmes arrondis que DocumentLine::calculate). */
    public function getLineRemainingTtc(DocumentLine $line): float
    {
        $company = $line->document?->company;
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $remaining = AmountService::round(max(0, (float) $line->quantity - $this->getInvoicedQuantity($line)), 3, 'half_up');
        if ($remaining <= 0.0005) {
            return 0.0;
        }
        $gross = $remaining * (float) $line->unitPrice;
        $discount = AmountService::round($gross * ((float) $line->discountPercent / 100), $decimals, $mode);
        $ht = AmountService::round($gross - $discount, $decimals, $mode);
        $tax = AmountService::round($ht * ((float) $line->taxRate / 100), $decimals, $mode);

        return AmountService::round($ht + $tax, $decimals, $mode);
    }

    /** Reste à facturer TTC d'un bon de livraison validé. */
    public function getDeliveryRemainingAmount(CommercialDocument $delivery): float
    {
        if ($delivery->type !== 'delivery') {
            return 0.0;
        }
        $total = 0.0;
        foreach ($delivery->lines as $line) {
            $total += $this->getLineRemainingTtc($line);
        }

        return AmountService::roundForCompany($delivery->company, $total);
    }

    /** Sommes déjà encaissées et affectées à ce bon de livraison. */
    public function getDeliveryPaidAmount(CommercialDocument $delivery): float
    {
        $sum = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(a.amount), 0)')
            ->from(PaymentAllocation::class, 'a')
            ->andWhere('a.document = :delivery')
            ->setParameter('delivery', $delivery)
            ->getQuery()
            ->getSingleScalarResult();

        return AmountService::roundForCompany($delivery->company, (float) $sum);
    }

    /** Montant encore encaissable sur un BL : reste à facturer diminution des acomptes déjà reçus. */
    public function getDeliveryPayableAmount(CommercialDocument $delivery): float
    {
        if ($delivery->type !== 'delivery' || $delivery->status !== 'validated') {
            return 0.0;
        }

        return AmountService::roundForCompany($delivery->company, max(0, $this->getDeliveryRemainingAmount($delivery) - $this->getDeliveryPaidAmount($delivery)));
    }

    /**
     * Bons de livraison validés, non facturés (ou partiellement) et encore encaissables.
     *
     * @return list<array{delivery: CommercialDocument, remaining: float, paid: float, payable: float}>
     */
    public function getPayableDeliveries(ThirdParty $thirdParty, ?User $scopeOwner = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        $company = $thirdParty->company;
        if (!$company || !$thirdParty->isCustomer()) {
            return [];
        }

        return $this->getInvoiceableDeliveries($company, $scopeOwner, $from, $to, $thirdParty);
    }

    /**
     * Bons de livraison validés restant à facturer, sur tout ou partie du portefeuille.
     *
     * @return list<array{delivery: CommercialDocument, remaining: float, paid: float, payable: float}>
     */
    public function getInvoiceableDeliveries(Company $company, ?User $scopeOwner = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, ?ThirdParty $thirdParty = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('d', 't', 'o')
            ->from(CommercialDocument::class, 'd')
            ->join('d.thirdParty', 't')
            ->leftJoin('d.owner', 'o')
            ->andWhere('d.company = :company')
            ->andWhere('d.type = :type')
            ->andWhere('d.status = :status')
            ->setParameter('company', $company)
            ->setParameter('type', 'delivery')
            ->setParameter('status', 'validated')
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('d.issueDate', 'ASC')
            ->addOrderBy('d.id', 'ASC');
        if ($thirdParty) {
            $qb->andWhere('d.thirdParty = :tp')->setParameter('tp', $thirdParty);
        }
        if ($scopeOwner) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $scopeOwner);
        }
        if ($from) {
            $qb->andWhere('d.issueDate >= :from')->setParameter('from', $from);
        }
        if ($to) {
            $qb->andWhere('d.issueDate <= :to')->setParameter('to', $to);
        }

        $rows = [];
        $tolerance = AmountService::tolerance($company);
        /** @var CommercialDocument $delivery */
        foreach ($qb->getQuery()->getResult() as $delivery) {
            $remaining = $this->getDeliveryRemainingAmount($delivery);
            if ($remaining <= $tolerance) {
                continue;
            }
            $paid = $this->getDeliveryPaidAmount($delivery);
            $rows[] = [
                'delivery' => $delivery,
                'remaining' => $remaining,
                'paid' => $paid,
                'payable' => AmountService::roundForCompany($company, max(0, $remaining - $paid)),
            ];
        }

        return $rows;
    }

    /**
     * Avoirs validés du client pouvant être imputés sur une nouvelle facture
     * (imputés sur leur facture d'origine ou pas encore imputés).
     *
     * @return list<CommercialDocument>
     */
    public function getTransferableCreditNotes(ThirdParty $thirdParty, ?User $scopeOwner = null): array
    {
        $company = $thirdParty->company;
        if (!$company) {
            return [];
        }

        return $this->getInvoiceableCreditNotes($company, $scopeOwner, $thirdParty);
    }

    /**
     * Avoirs clients validés disponibles pour une imputation sur une nouvelle facture.
     *
     * @return list<CommercialDocument>
     */
    public function getInvoiceableCreditNotes(Company $company, ?User $scopeOwner = null, ?ThirdParty $thirdParty = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('c', 'p', 'i', 'o', 't')
            ->from(CommercialDocument::class, 'c')
            ->join('c.thirdParty', 't')
            ->leftJoin('c.parent', 'p')
            ->leftJoin('c.imputedInvoice', 'i')
            ->leftJoin('c.owner', 'o')
            ->andWhere('c.company = :company')
            ->andWhere('c.type = :type')
            ->andWhere('c.status = :status')
            ->setParameter('company', $company)
            ->setParameter('type', 'credit_note')
            ->setParameter('status', 'validated')
            ->orderBy('t.name', 'ASC')
            ->addOrderBy('c.issueDate', 'DESC')
            ->addOrderBy('c.id', 'DESC');
        if ($thirdParty) {
            $qb->andWhere('c.thirdParty = :tp')->setParameter('tp', $thirdParty);
        }
        if ($scopeOwner) {
            $qb->andWhere('c.owner = :owner')->setParameter('owner', $scopeOwner);
        }

        $rows = [];
        /** @var CommercialDocument $credit */
        foreach ($qb->getQuery()->getResult() as $credit) {
            $imputed = $credit->imputedInvoice;
            $parent = $credit->parent;
            if ($imputed === null || ($parent !== null && $imputed->id === $parent->id)) {
                $rows[] = $credit;
            }
        }

        return $rows;
    }

    /**
     * À la validation d'une facture issue d'un ou plusieurs BL, transfère sur la facture
     * les acomptes encaissés sur ces BL, dans la limite de son solde. L'éventuel excédent
     * reste affecté au BL.
     */
    public function transferDeliveryAllocations(CommercialDocument $invoice): float
    {
        $deliveryIds = [];
        foreach ($invoice->lines as $line) {
            $sourceDocument = $line->sourceLine?->document;
            if ($sourceDocument && $sourceDocument->type === 'delivery') {
                $deliveryIds[$sourceDocument->id] = true;
            }
        }
        if (!$deliveryIds) {
            return 0.0;
        }
        $company = $invoice->company;
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $tolerance = AmountService::tolerance($company);
        $remaining = $this->getBalance($invoice);
        if ($remaining <= $tolerance) {
            return 0.0;
        }

        /** @var list<PaymentAllocation> $allocations */
        $allocations = $this->em->createQueryBuilder()
            ->select('a', 'p', 'd')
            ->from(PaymentAllocation::class, 'a')
            ->join('a.payment', 'p')
            ->join('a.document', 'd')
            ->andWhere('d.id IN (:ids)')
            ->setParameter('ids', array_keys($deliveryIds))
            ->orderBy('p.date', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        $transferred = 0.0;
        foreach ($allocations as $allocation) {
            if ($remaining <= $tolerance) {
                break;
            }
            $amount = AmountService::round((float) $allocation->amount, $decimals, $mode);
            $take = AmountService::round(min($amount, $remaining), $decimals, $mode);
            if ($take <= $tolerance) {
                continue;
            }
            if ($take >= $amount - $tolerance) {
                $allocation->document = $invoice;
            } else {
                $allocation->amount = number_format(AmountService::round($amount - $take, $decimals, $mode), $decimals, '.', '');
                $moved = new PaymentAllocation();
                $moved->document = $invoice;
                $moved->amount = number_format($take, $decimals, '.', '');
                $allocation->payment?->addAllocation($moved);
                $this->em->persist($moved);
            }
            $remaining = AmountService::round(max(0, $remaining - $take), $decimals, $mode);
            $transferred = AmountService::round($transferred + $take, $decimals, $mode);
        }
        if ($transferred > $tolerance) {
            $this->em->flush();
        }

        return $transferred;
    }

    /**
     * Encours client : somme des soldes des factures ouvertes.
     * Les commandes confirmées non facturées sont ajoutées via $extraExposure.
     */
    public function getCustomerOutstanding(ThirdParty $thirdParty, float $extraExposure = 0.0): float
    {
        $total = $extraExposure;
        foreach ($this->getOpenInvoices($thirdParty) as $invoice) {
            $total += $this->getBalance($invoice);
        }

        return AmountService::roundForCompany($thirdParty->company, $total);
    }

    /**
     * @return array{invoices: list<array{invoice: CommercialDocument, balance: float, daysOverdue: int}>, buckets: array<string, float>, total: float}
     */
    public function getAging(Company $company, ?User $scopeOwner = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('d')
            ->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :company')
            ->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->setParameter('company', $company)
            ->setParameter('type', 'invoice')
            ->setParameter('statuses', ['validated', 'partially_paid', 'paid'])
            ->orderBy('d.dueDate', 'ASC');
        if ($scopeOwner) {
            $qb->andWhere('d.owner = :owner')->setParameter('owner', $scopeOwner);
        }

        $tolerance = AmountService::tolerance($company);
        $decimals = AmountService::decimalsFor($company);
        $mode = AmountService::modeFor($company);
        $buckets = ['not_due' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, '90_plus' => 0.0];
        $rows = [];
        $total = 0.0;
        /** @var CommercialDocument $invoice */
        foreach ($qb->getQuery()->getResult() as $invoice) {
            $balance = $this->getBalance($invoice);
            if ($balance <= $tolerance) {
                continue;
            }
            $days = $this->getDaysOverdue($invoice);
            if ($days <= 0) {
                $buckets['not_due'] += $balance;
            } elseif ($days <= 30) {
                $buckets['1_30'] += $balance;
            } elseif ($days <= 60) {
                $buckets['31_60'] += $balance;
            } elseif ($days <= 90) {
                $buckets['61_90'] += $balance;
            } else {
                $buckets['90_plus'] += $balance;
            }
            $total += $balance;
            $rows[] = ['invoice' => $invoice, 'balance' => $balance, 'daysOverdue' => $days];
        }
        foreach ($buckets as $key => $value) {
            $buckets[$key] = AmountService::round($value, $decimals, $mode);
        }

        return ['invoices' => $rows, 'buckets' => $buckets, 'total' => AmountService::round($total, $decimals, $mode)];
    }
}
