<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Opportunity;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\SupplierInvoice;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Indicateurs du tableau de bord avancé : KPI avec comparaison, séries, classements, trésorerie prévisionnelle. */
class AnalyticsService
{
    private const SALES_STATUSES = ['validated', 'partially_paid', 'paid'];

    public function __construct(private readonly EntityManagerInterface $em, private readonly InvoiceService $invoices)
    {
    }

    /**
     * Agrège factures (+) et avoirs (−) validés de la période, en devise de la société.
     *
     * @return array{revenue: float, cost: float, count: int, byMonth: array<string, array{rev: float, margin: float}>, byCustomer: array<string, array{name: string, id: int, rev: float}>, byProduct: array<string, array{name: string, sku: string, id: int, rev: float, margin: float, qty: float}>, byCategory: array<string, float>, byOwner: array<string, float>}
     */
    public function sales(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, ?User $scope = null): array
    {
        $qb = $this->em->createQueryBuilder()->select('d', 'l', 'p', 't', 'o')->from(CommercialDocument::class, 'd')
            ->join('d.lines', 'l')->leftJoin('l.product', 'p')->leftJoin('d.thirdParty', 't')->leftJoin('d.owner', 'o')
            ->andWhere('d.company = :c')->andWhere('d.type IN (:t)')->andWhere('d.status IN (:s)')
            ->andWhere('d.issueDate >= :f')->andWhere('d.issueDate < :to')->andWhere("d.invoiceKind = 'standard'")
            ->setParameter('c', $company)->setParameter('t', ['invoice', 'credit_note'])->setParameter('s', self::SALES_STATUSES)
            ->setParameter('f', $from)->setParameter('to', $to);
        if ($scope) {
            $qb->andWhere('d.owner = :me')->setParameter('me', $scope);
        }
        $r = ['revenue' => 0.0, 'cost' => 0.0, 'count' => 0, 'byMonth' => [], 'byCustomer' => [], 'byProduct' => [], 'byCategory' => [], 'byOwner' => [], 'ownerMargin' => []];
        $seen = [];
        foreach ($qb->getQuery()->getResult() as $d) {
            /** @var CommercialDocument $d */
            $sign = $d->type === 'credit_note' ? -1 : 1;
            $rate = $d->getRate();
            if ($d->type === 'invoice' && !isset($seen[$d->id])) {
                ++$r['count'];
                $seen[$d->id] = true;
            }
            $month = $d->issueDate->format('Y-m');
            $r['byMonth'][$month] ??= ['rev' => 0.0, 'margin' => 0.0];
            foreach ($d->lines as $l) {
                /** @var DocumentLine $l */
                $rev = $sign * (float) $l->totalHt * $rate;
                $cost = 0.0;
                if ($l->product && $l->lineKind !== 'shipping' && $l->product->isStockable()) {
                    $unitCost = (float) ($l->product->avgCost ?: $l->product->purchaseCost);
                    $cost = $sign * (float) $l->quantity * $unitCost;
                }
                $r['revenue'] += $rev;
                $r['cost'] += $cost;
                $r['byMonth'][$month]['rev'] += $rev;
                $r['byMonth'][$month]['margin'] += $rev - $cost;
                $cid = (string) ($d->thirdParty?->id ?? 0);
                $r['byCustomer'][$cid] ??= ['name' => $d->thirdParty?->name ?? '—', 'id' => (int) $cid, 'rev' => 0.0];
                $r['byCustomer'][$cid]['rev'] += $rev;
                if ($l->product) {
                    $pid = (string) $l->product->id;
                    $r['byProduct'][$pid] ??= ['name' => $l->product->name, 'sku' => $l->product->sku, 'id' => $l->product->id, 'rev' => 0.0, 'margin' => 0.0, 'qty' => 0.0];
                    $r['byProduct'][$pid]['rev'] += $rev;
                    $r['byProduct'][$pid]['margin'] += $rev - $cost;
                    $r['byProduct'][$pid]['qty'] += $sign * (float) $l->quantity;
                }
                $cat = $l->product?->category ?: 'Sans catégorie';
                $r['byCategory'][$cat] = ($r['byCategory'][$cat] ?? 0.0) + $rev;
                $owner = $d->owner?->name ?? 'Non assigné';
                $r['byOwner'][$owner] = ($r['byOwner'][$owner] ?? 0.0) + $rev;
                $r['ownerMargin'][$owner] = ($r['ownerMargin'][$owner] ?? 0.0) + $rev - $cost;
            }
        }
        ksort($r['byMonth']);

        return $r;
    }

    /** @return array<string, float|int> */
    public function flows(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, ?User $scope = null): array
    {
        $scalar = function (string $dql, array $params): float {
            $q = $this->em->createQuery($dql);
            foreach ($params as $k => $v) {
                $q->setParameter($k, $v);
            }

            return (float) $q->getSingleScalarResult();
        };
        $base = ['c' => $company, 'f' => $from, 'to' => $to];
        $ownerSql = $scope ? ' AND d.owner = :me' : '';
        $ownerParam = $scope ? ['me' => $scope] : [];
        $collected = $scalar("SELECT COALESCE(SUM(p.amount), 0) FROM ".Payment::class." p WHERE p.company = :c AND p.status <> 'cancelled' AND p.date >= :f AND p.date < :to", $base);
        $orders = $this->em->createQuery('SELECT COUNT(d.id), COALESCE(SUM(d.totalBase), 0) FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'order' AND d.status <> 'cancelled' AND d.status <> 'draft' AND d.issueDate >= :f AND d.issueDate < :to".$ownerSql)
            ->setParameters($base + $ownerParam)->getSingleResult();
        $quotes = (int) $scalar('SELECT COUNT(d.id) FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'quote' AND d.status NOT IN ('draft','cancelled') AND d.issueDate >= :f AND d.issueDate < :to".$ownerSql, $base + $ownerParam);
        $won = (int) $scalar('SELECT COUNT(d.id) FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'quote' AND d.status IN ('accepted','converted') AND d.issueDate >= :f AND d.issueDate < :to".$ownerSql, $base + $ownerParam);
        $purchases = $scalar('SELECT COALESCE(SUM(s.subtotal), 0) FROM '.SupplierInvoice::class." s WHERE s.company = :c AND s.status NOT IN ('draft','cancelled') AND s.invoiceDate >= :f AND s.invoiceDate < :to", $base);

        return ['collected' => $collected, 'orders' => (int) $orders[1], 'ordersAmount' => (float) $orders[2], 'quotes' => $quotes, 'quotesWon' => $won, 'purchases' => $purchases];
    }

    /** Situation instantanée (hors période) : encours, impayés, stock, ruptures, pipeline. @return array<string, mixed> */
    public function snapshot(Company $company, ?User $scope = null): array
    {
        $aging = $this->invoices->getAging($company, $scope);
        $overdue = 0.0;
        $overdueCount = 0;
        foreach ($aging['invoices'] as $row) {
            if ($row['daysOverdue'] > 0) {
                $overdue += $row['balance'];
                ++$overdueCount;
            }
        }
        $stockValue = (float) $this->em->createQuery('SELECT COALESCE(SUM(l.quantity * CASE WHEN p.avgCost > 0 THEN p.avgCost ELSE p.purchaseCost END), 0) FROM '.StockLevel::class.' l JOIN l.product p WHERE p.company = :c')->setParameter('c', $company)->getSingleScalarResult();
        $ruptures = 0;
        $totals = $this->em->createQuery('SELECT p.id, p.minStock, COALESCE(SUM(l.quantity - l.reserved - l.blocked), 0) av FROM '.Product::class.' p LEFT JOIN '.StockLevel::class." l WITH l.product = p WHERE p.company = :c AND p.active = true AND p.type = 'stockable' GROUP BY p.id, p.minStock")->setParameter('c', $company)->getResult();
        foreach ($totals as $t) {
            if ((float) $t['av'] <= (float) $t['minStock'] && (float) $t['minStock'] > 0) {
                ++$ruptures;
            }
        }
        $pipeline = [];
        $weighted = 0.0;
        $qb = $this->em->createQueryBuilder()->select('o')->from(Opportunity::class, 'o')->andWhere('o.company = :c')->andWhere('o.stage NOT IN (:closed)')->setParameter('c', $company)->setParameter('closed', ['won', 'lost']);
        if ($scope) {
            $qb->andWhere('o.owner = :me')->setParameter('me', $scope);
        }
        foreach ($qb->getQuery()->getResult() as $o) {
            $label = Opportunity::STAGES[$o->stage]['label'] ?? $o->stage;
            $pipeline[$label] = ($pipeline[$label] ?? 0.0) + (float) $o->amount;
            $weighted += $o->getWeightedAmount();
        }

        return ['outstanding' => (float) $aging['total'], 'overdue' => $overdue, 'overdueCount' => $overdueCount, 'aging' => $aging['buckets'], 'stockValue' => $stockValue, 'ruptures' => $ruptures, 'pipeline' => $pipeline, 'pipelineWeighted' => $weighted];
    }

    /**
     * Trésorerie prévisionnelle sur 8 semaines : encaissements (factures clients ouvertes) − décaissements (factures fournisseurs ouvertes).
     *
     * @return list<array{label: string, in: float, out: float, cumul: float}>
     */
    public function cashForecast(Company $company, ?User $scope = null, int $weeks = 8): array
    {
        $today = new \DateTimeImmutable('today');
        $weeksData = [];
        for ($i = 0; $i <= $weeks; ++$i) {
            $weeksData[$i] = ['label' => $i === 0 ? 'En retard / sem. 1' : 'S+'.$i, 'in' => 0.0, 'out' => 0.0];
        }
        $idx = static function (?\DateTimeImmutable $due) use ($today, $weeks): int {
            if (!$due) {
                return 1;
            }
            $days = (int) $today->diff($due)->format('%r%a');

            return max(1, min($weeks, (int) floor($days / 7) + 1));
        };
        foreach ($this->invoices->getAging($company, $scope)['invoices'] as $row) {
            $inv = $row['invoice'];
            $i = $row['daysOverdue'] > 0 ? 0 : $idx($inv->dueDate);
            $weeksData[$i]['in'] += (float) $row['balance'];
        }
        foreach ($this->em->getRepository(SupplierInvoice::class)->findBy(['company' => $company]) as $s) {
            if (in_array($s->status, ['draft', 'cancelled', 'paid'], true) || $s->getBalance() <= 0.004) {
                continue;
            }
            $i = $s->dueDate && $s->dueDate < $today ? 0 : $idx($s->dueDate);
            $weeksData[$i]['out'] += $s->getBalance();
        }
        $cum = 0.0;
        foreach ($weeksData as &$w) {
            $cum += $w['in'] - $w['out'];
            $w['cumul'] = AmountService::roundForCompany($company, $cum);
            $w['in'] = AmountService::roundForCompany($company, $w['in']);
            $w['out'] = AmountService::roundForCompany($company, $w['out']);
        }

        return array_values($weeksData);
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} borne haute exclusive */
    public static function resolvePeriod(string $preset, ?string $from, ?string $to): array
    {
        $today = new \DateTimeImmutable('today');
        $end = $today->modify('+1 day');
        switch ($preset) {
            case 'month':
                return [$today->modify('first day of this month'), $end];
            case 'quarter':
                $m = (int) $today->format('n');
                $qStart = $today->setDate((int) $today->format('Y'), intdiv($m - 1, 3) * 3 + 1, 1);

                return [$qStart, $end];
            case 'year':
                return [$today->setDate((int) $today->format('Y'), 1, 1), $end];
            case 'custom':
                $f = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from) ? new \DateTimeImmutable((string) $from) : $today->modify('-30 days');
                $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $to) ? (new \DateTimeImmutable((string) $to))->modify('+1 day') : $end;

                return $t > $f ? [$f, $t] : [$f, $f->modify('+1 day')];
            case '7d':
                return [$today->modify('-6 days'), $end];
            case '90d':
                return [$today->modify('-89 days'), $end];
            default:
                return [$today->modify('-29 days'), $end];
        }
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null */
    public static function comparePeriod(string $mode, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        if ($mode === 'year') {
            return [$from->modify('-1 year'), $to->modify('-1 year')];
        }
        if ($mode === 'none') {
            return null;
        }
        $days = (int) $from->diff($to)->format('%a');

        return [$from->modify('-'.$days.' days'), $from];
    }
}
