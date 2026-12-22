<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\CashSession;
use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;
use App\Entity\Company;
use App\Entity\InvoiceDispute;
use App\Entity\Opportunity;
use App\Entity\PaymentPromise;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\SalesTarget;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\SupplierInvoice;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Indicateurs par domaine du tableau de bord avancé : ventes, stock, achats, finance, caisse, CRM.
 * Chaque indicateur : label, value, fmt (money|pct|int|days|qty), hint, link, status (ok|warn|bad|null).
 */
class IndicatorService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnalyticsService $analytics,
        private readonly InvoiceService $invoices,
        private readonly DunningService $dunning,
    ) {
    }

    /** @return list<array{key: string, label: string, icon: string, items: list<array<string, mixed>>, tables: list<array{title: string, columns: list<string>, rows: list<list<mixed>>}>}> */
    public function domains(Company $company, ?User $scope = null): array
    {
        $r = static fn (Company $c, float $v): float => AmountService::roundForCompany($c, $v);
        $today = new \DateTimeImmutable('today');
        $tomorrow = $today->modify('+1 day');
        $i = static fn (string $label, mixed $value, string $fmt = 'money', ?string $hint = null, ?string $link = null, ?string $status = null): array => compact('label', 'value', 'fmt', 'hint', 'link', 'status');
        $dec = fn (float $v) => $r($company, $v);

        // ---- Ventes ----
        $day = $this->analytics->sales($company, $today, $tomorrow, $scope);
        $weekStart = $today->modify('monday this week');
        $week = $this->analytics->sales($company, $weekStart, $tomorrow, $scope);
        $monthStart = $today->modify('first day of this month');
        $month = $this->analytics->sales($company, $monthStart, $tomorrow, $scope);
        $q90 = $this->analytics->sales($company, $today->modify('-90 days'), $tomorrow, $scope);
        $flows = $this->analytics->flows($company, $today->modify('-90 days'), $tomorrow, $scope);
        [$posRev, $otherRev] = $this->channelRevenue($company, $monthStart, $tomorrow);
        $sales = [
            $i('CA du jour (HT)', $dec($day['revenue']), 'money', $day['count'].' facture(s)'),
            $i('CA de la semaine (HT)', $dec($week['revenue']), 'money', 'depuis lundi'),
            $i('CA du mois — caisse', $dec($posRev), 'money', 'ventes comptoir'),
            $i('CA du mois — hors caisse', $dec($otherRev), 'money', 'facturation classique'),
            $i('Conversion devis → accepté (90 j)', $flows['quotes'] > 0 ? round($flows['quotesWon'] / $flows['quotes'] * 100, 1) : null, 'pct', $flows['quotesWon'].' / '.$flows['quotes'].' devis', '/ventes/devis', $flows['quotes'] > 0 && $flows['quotesWon'] / $flows['quotes'] < 0.25 ? 'warn' : null),
        ];
        $ownerRows = [];
        foreach ($month['byOwner'] as $name => $rev) {
            $m = $month['ownerMargin'][$name] ?? 0.0;
            $ownerRows[] = [$name, $dec($rev), $dec($m), $rev > 0.004 ? round($m / $rev * 100, 1) : null];
        }
        usort($ownerRows, static fn ($a, $b) => $b[1] <=> $a[1]);
        $inactive = $this->inactiveCustomers($company, 90, $scope);
        // Objectif mensuel : société (owner null) et par commercial, avancement et projection linéaire fin de mois
        $targets = $this->em->getRepository(SalesTarget::class)->findBy(['company' => $company, 'year' => (int) $today->format('Y'), 'month' => (int) $today->format('n')]);
        $daysIn = (int) $today->format('t');
        $elapsed = (int) $today->format('j');
        $targetRows = [];
        foreach ($targets as $t) {
            $amount = (float) $t->amount;
            if ($amount <= 0) {
                continue;
            }
            if ($t->owner === null) {
                $done = $month['revenue'];
                $label = 'Société';
                $sales[] = $i('Objectif du mois (société)', $dec($amount), 'money', 'réalisé '.number_format($done, AmountService::decimalsFor($company), ',', ' '), '/objectifs');
                $sales[] = $i('Avancement de l’objectif', round($done / $amount * 100, 1), 'pct', 'projection fin de mois : '.number_format($done / max(1, $elapsed) * $daysIn / $amount * 100, 0).' %', '/objectifs', $done / max(1, $elapsed) * $daysIn >= $amount ? 'ok' : ($done / $amount * 100 >= $elapsed / $daysIn * 100 * 0.8 ? 'warn' : 'bad'));
            } else {
                $done = (float) ($month['byOwner'][$t->owner->name] ?? 0.0);
                $label = $t->owner->name;
            }
            $targetRows[] = [$label, $dec($amount), $dec($done), round($done / $amount * 100, 1)];
        }
        usort($targetRows, static fn ($a, $b) => [$a[0] !== 'Société', $a[0]] <=> [$b[0] !== 'Société', $b[0]]);
        $salesTables = [
            ['title' => 'Objectifs du mois', 'columns' => ['Périmètre', 'Objectif|money', 'Réalisé|money', 'Avancement %|pct'], 'rows' => $targetRows],
            ['title' => 'Marge par commercial (mois en cours)', 'columns' => ['Commercial', 'CA HT|money', 'Marge|money', 'Taux %|pct'], 'rows' => $ownerRows],
            ['title' => 'Clients sans commande depuis 90 jours', 'columns' => ['Client', 'Dernière facture|date', 'CA cumulé|money'], 'rows' => array_slice($inactive, 0, 10)],
        ];

        // ---- Stock ----
        $snap = $this->analytics->snapshot($company, $scope);
        $cogs90 = $q90['cost'];
        $stockValue = $snap['stockValue'];
        $rotation = $stockValue > 0.004 ? round($cogs90 * (365 / 90) / $stockValue, 2) : null;
        $daysStock = $cogs90 > 0.004 ? round($stockValue / ($cogs90 / 90), 0) : null;
        [$dormantN, $dormantV] = $this->dormantStock($company, 90);
        [$overN, $overV] = $this->overstock($company);
        [$expN, $expV] = $this->expiringLots($company, 30);
        $heldV = $this->heldValue($company);
        $scrapV = $this->scrapValue($company, 90);
        $stock = [
            $i('Valeur du stock', $dec($stockValue), 'money', null, '/stocks'),
            $i('Rotation annualisée', $rotation, 'qty', 'coût des ventes 90 j ÷ stock', null, $rotation !== null && $rotation < 2 ? 'warn' : null),
            $i('Jours de stock', $daysStock, 'days', 'au rythme des 90 derniers jours', null, $daysStock !== null && $daysStock > 180 ? 'warn' : null),
            $i('Articles sous le seuil', $snap['ruptures'], 'int', 'disponible ≤ seuil minimum', '/stocks', $snap['ruptures'] > 0 ? 'bad' : 'ok'),
            $i('Surstocks', $overN, 'int', 'valeur '.number_format($overV, AmountService::decimalsFor($company), ',', ' '), null, $overN > 0 ? 'warn' : 'ok'),
            $i('Articles dormants (90 j)', $dormantN, 'int', 'valeur '.number_format($dormantV, AmountService::decimalsFor($company), ',', ' '), null, $dormantN > 0 ? 'warn' : 'ok'),
            $i('Lots périmés ou à moins de 30 j', $expN, 'int', 'valeur '.number_format($expV, AmountService::decimalsFor($company), ',', ' '), '/stocks/lots', $expN > 0 ? 'bad' : 'ok'),
            $i('Stock bloqué / en quarantaine', $dec($heldV), 'money', 'valorisé au coût moyen', null, $heldV > 0 ? 'warn' : 'ok'),
            $i('Taux de perte / casse (90 j)', $stockValue > 0.004 ? round($scrapV / $stockValue * 100, 2) : null, 'pct', 'casse ÷ valeur du stock'),
        ];

        // ---- Achats ----
        [$lead, $leadN] = $this->supplierLeadTime($company);
        [$okLines, $allLines] = $this->receiptQuality($company);
        $discrepancies = (int) $this->em->createQuery('SELECT COUNT(s.id) FROM '.SupplierInvoice::class." s WHERE s.company = :c AND s.matchStatus = 'discrepancy' AND s.status NOT IN ('paid','cancelled')")->setParameter('c', $company)->getSingleScalarResult();
        $lateOrders = $this->lateOrders($company);
        $purchases = [
            $i('Délai moyen de livraison fournisseur', $lead, 'days', $leadN.' réception(s) liée(s) à une commande', null, $lead !== null && $lead > 15 ? 'warn' : null),
            $i('Réception conforme (contrôle qualité)', $allLines > 0 ? round($okLines / $allLines * 100, 1) : null, 'pct', $okLines.' / '.$allLines.' lignes', null, $allLines > 0 && $okLines / $allLines < 0.95 ? 'warn' : null),
            $i('Factures fournisseur en écart (3 voies)', $discrepancies, 'int', 'prix ou quantités différents de la commande', '/achats/factures', $discrepancies > 0 ? 'bad' : 'ok'),
            $i('Commandes fournisseur en retard', count($lateOrders), 'int', 'date de livraison prévue dépassée', '/achats', $lateOrders ? 'bad' : 'ok'),
        ];
        $purchaseTables = [['title' => 'Commandes fournisseur en retard', 'columns' => ['Commande', 'Fournisseur', 'Prévue le|date', 'Retard (j)|int'], 'rows' => array_slice($lateOrders, 0, 10)]];

        // ---- Finance ----
        $aging = $snap['aging'];
        $over60 = ($aging['61_90'] ?? 0) + ($aging['90_plus'] ?? 0);
        $broken = (int) $this->em->createQuery('SELECT COUNT(p.id) FROM '.PaymentPromise::class." p WHERE p.company = :c AND p.status = 'broken'")->setParameter('c', $company)->getSingleScalarResult();
        $disputes = (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.InvoiceDispute::class." d WHERE d.company = :c AND d.status = 'open'")->setParameter('c', $company)->getSingleScalarResult();
        $over = $this->dunning->overpayments($company);
        $overSum = array_sum(array_column($over, 'amount'));
        $forecast = $this->analytics->cashForecast($company, $scope, 8);
        $in30 = array_sum(array_map(static fn ($w, $k) => $k <= 4 ? $w['in'] : 0, $forecast, array_keys($forecast)));
        $out30 = array_sum(array_map(static fn ($w, $k) => $k <= 4 ? $w['out'] : 0, $forecast, array_keys($forecast)));
        $dso = $q90['revenue'] > 0.004 ? round($snap['outstanding'] / $q90['revenue'] * 90, 0) : null;
        $finance = [
            $i('DSO réel (90 j)', $dso, 'days', 'encours ÷ CA × 90', '/finance/echeances', $dso !== null && $dso > 60 ? 'warn' : null),
            $i('Créances à plus de 60 jours', $dec($over60), 'money', null, '/finance/echeances', $over60 > 0.004 ? 'bad' : 'ok'),
            $i('Promesses de paiement non tenues', $broken, 'int', null, '/finance/relances', $broken > 0 ? 'bad' : 'ok'),
            $i('Litiges ouverts', $disputes, 'int', null, '/finance/relances', $disputes > 0 ? 'warn' : 'ok'),
            $i('Trésorerie prévisionnelle à 30 jours', $dec($in30 - $out30), 'money', 'encaissements '.number_format($in30, 0, ',', ' ').' − décaissements '.number_format($out30, 0, ',', ' '), null, $in30 - $out30 < 0 ? 'bad' : 'ok'),
            $i('Trop-perçus à affecter', $dec($overSum), 'money', count($over).' règlement(s)', '/finance/relances', $over ? 'warn' : 'ok'),
        ];

        // ---- Caisse ----
        $pos = $this->posFigures($company, $today->modify('-30 days'), $tomorrow);
        $cash = [
            $i('Panier moyen caisse (30 j)', $pos['count'] > 0 ? $dec($pos['revenue'] / $pos['count']) : null, 'money', $pos['count'].' ticket(s)', '/caisse'),
            $i('Remises accordées en caisse (30 j)', $dec($pos['discount']), 'money', $pos['revenue'] + $pos['discount'] > 0.004 ? round($pos['discount'] / ($pos['revenue'] + $pos['discount']) * 100, 1).' % du brut' : null),
            $i('Écarts de caisse (30 j)', $dec($pos['variance']), 'money', $pos['badSessions'].' session(s) avec écart', '/caisse', $pos['badSessions'] > 0 ? 'bad' : 'ok'),
            $i('Retours / avoirs (30 j)', $pos['credits'], 'int', 'avoirs validés', '/retours'),
        ];
        $cashTables = [['title' => 'Écarts par session de caisse (30 j)', 'columns' => ['Ouverte|date', 'Caissier', 'Attendu|money', 'Compté|money', 'Écart|money'], 'rows' => $pos['sessions']]];

        // ---- CRM ----
        [$avgDays, $wonN] = $this->opportunityDuration($company);
        $stale = $this->staleOpportunities($company, 14, $scope);
        $crm = [
            $i('Pipeline pondéré', $dec($snap['pipelineWeighted']), 'money', null, '/crm/opportunites'),
            $i('Durée moyenne d’une opportunité gagnée', $avgDays, 'days', $wonN.' opportunité(s) gagnée(s)'),
            $i('Opportunités sans activité depuis 14 jours', count($stale), 'int', 'à relancer', '/crm/opportunites', $stale ? 'warn' : 'ok'),
        ];
        $crmTables = [['title' => 'Opportunités à relancer', 'columns' => ['Opportunité', 'Étape', 'Montant|money', 'Dernière modif.|date'], 'rows' => array_slice($stale, 0, 10)]];

        return [
            ['key' => 'sales', 'label' => 'Ventes', 'icon' => 'shopping-cart', 'items' => $sales, 'tables' => $salesTables],
            ['key' => 'stock', 'label' => 'Stock', 'icon' => 'boxes', 'items' => $stock, 'tables' => []],
            ['key' => 'purchases', 'label' => 'Achats', 'icon' => 'shopping-bag', 'items' => $purchases, 'tables' => $purchaseTables],
            ['key' => 'finance', 'label' => 'Finance', 'icon' => 'wallet', 'items' => $finance, 'tables' => []],
            ['key' => 'cash', 'label' => 'Caisse', 'icon' => 'store', 'items' => $cash, 'tables' => $cashTables],
            ['key' => 'crm', 'label' => 'CRM', 'icon' => 'target', 'items' => $crm, 'tables' => $crmTables],
        ];
    }

    /** @return array{0: float, 1: float} */
    private function channelRevenue(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->em->createQuery('SELECT CASE WHEN d.cashSession IS NULL THEN 0 ELSE 1 END ch, d.type t, COALESCE(SUM(d.subtotal * d.totalBase / CASE WHEN d.total = 0 THEN 1 ELSE d.total END), 0) s FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type IN ('invoice','credit_note') AND d.status IN ('validated','partially_paid','paid') AND d.invoiceKind = 'standard' AND d.issueDate >= :f AND d.issueDate < :t GROUP BY ch, t")
            ->setParameters(['c' => $company, 'f' => $from, 't' => $to])->getResult();
        $v = [0 => 0.0, 1 => 0.0];
        foreach ($rows as $row) {
            $v[(int) $row['ch']] += ($row['t'] === 'credit_note' ? -1 : 1) * (float) $row['s'];
        }

        return [$v[1], $v[0]];
    }

    /** @return list<array{0: string, 1: \DateTimeImmutable, 2: float}> */
    private function inactiveCustomers(Company $company, int $days, ?User $scope): array
    {
        $qb = $this->em->createQueryBuilder()->select('t.name n', 'MAX(d.issueDate) last', 'SUM(d.totalBase) s')->from(CommercialDocument::class, 'd')->join('d.thirdParty', 't')
            ->andWhere('d.company = :c')->andWhere("d.type = 'invoice'")->andWhere("d.status IN ('validated','partially_paid','paid')")->andWhere("t.status = 'active'")
            ->groupBy('t.id', 't.name')->having('MAX(d.issueDate) < :lim')->orderBy('s', 'DESC')
            ->setParameter('c', $company)->setParameter('lim', new \DateTimeImmutable('today -'.$days.' days'));
        if ($scope) {
            $qb->andWhere('d.owner = :me')->setParameter('me', $scope);
        }

        return array_map(static fn ($r) => [$r['n'], new \DateTimeImmutable((string) $r['last']), (float) $r['s']], $qb->getQuery()->getResult());
    }

    /** @return array{0: int, 1: float} */
    private function dormantStock(Company $company, int $days): array
    {
        $moved = array_column($this->em->createQuery('SELECT DISTINCT IDENTITY(m.product) p FROM '.StockMovement::class." m WHERE m.company = :c AND m.type = 'delivery' AND m.createdAt >= :d")->setParameter('c', $company)->setParameter('d', new \DateTimeImmutable('today -'.$days.' days'))->getScalarResult(), 'p');
        $n = 0;
        $v = 0.0;
        foreach ($this->em->createQuery('SELECT IDENTITY(l.product) p, SUM(l.quantity) q, MAX(pr.avgCost) a, MAX(pr.purchaseCost) pc FROM '.StockLevel::class.' l JOIN l.product pr WHERE pr.company = :c GROUP BY l.product HAVING SUM(l.quantity) > 0')->setParameter('c', $company)->getResult() as $row) {
            if (!in_array($row['p'], $moved)) {
                ++$n;
                $v += (float) $row['q'] * (float) ((float) $row['a'] ?: $row['pc']);
            }
        }

        return [$n, $v];
    }

    /** @return array{0: int, 1: float} */
    private function overstock(Company $company): array
    {
        $n = 0;
        $v = 0.0;
        foreach ($this->em->createQuery('SELECT pr.maxStock mx, SUM(l.quantity) q, pr.avgCost a, pr.purchaseCost pc FROM '.StockLevel::class.' l JOIN l.product pr WHERE pr.company = :c AND pr.maxStock > 0 GROUP BY pr.id, pr.maxStock, pr.avgCost, pr.purchaseCost')->setParameter('c', $company)->getResult() as $row) {
            if ((float) $row['q'] > (float) $row['mx']) {
                ++$n;
                $v += ((float) $row['q'] - (float) $row['mx']) * (float) ((float) $row['a'] ?: $row['pc']);
            }
        }

        return [$n, $v];
    }

    /** @return array{0: int, 1: float} */
    private function expiringLots(Company $company, int $days): array
    {
        $n = 0;
        $v = 0.0;
        foreach ($this->em->createQuery('SELECT l FROM '.StockLot::class.' l JOIN l.product p WHERE p.company = :c AND l.quantity > 0 AND l.expiryDate IS NOT NULL AND l.expiryDate <= :d')->setParameter('c', $company)->setParameter('d', new \DateTimeImmutable('today +'.$days.' days'))->getResult() as $lot) {
            ++$n;
            $v += (float) $lot->quantity * (float) ((float) $lot->product->avgCost ?: $lot->product->purchaseCost);
        }

        return [$n, $v];
    }

    private function heldValue(Company $company): float
    {
        $v = 0.0;
        foreach ($this->em->getRepository(\App\Entity\StockHold::class)->findBy(['company' => $company, 'state' => 'active']) as $h) {
            $v += (float) $h->quantity * (float) ((float) $h->product->avgCost ?: $h->product->purchaseCost);
        }

        return $v;
    }

    private function scrapValue(Company $company, int $days): float
    {
        $v = 0.0;
        foreach ($this->em->createQuery('SELECT m FROM '.StockMovement::class." m WHERE m.company = :c AND m.type = 'scrap' AND m.createdAt >= :d")->setParameter('c', $company)->setParameter('d', new \DateTimeImmutable('today -'.$days.' days'))->getResult() as $m) {
            $v += abs((float) $m->quantity) * (float) $m->unitCost;
        }

        return $v;
    }

    /** @return array{0: ?float, 1: int} */
    private function supplierLeadTime(Company $company): array
    {
        $sum = 0;
        $n = 0;
        foreach ($this->em->createQuery('SELECT r FROM '.CommercialDocument::class." r JOIN r.parent o WHERE r.company = :c AND r.type = 'receipt' AND r.status = 'validated' AND o.type = 'purchase_order'")->setParameter('c', $company)->setMaxResults(500)->getResult() as $r) {
            $sum += max(0, (int) $r->parent->issueDate->diff($r->issueDate)->format('%r%a'));
            ++$n;
        }

        return [$n ? round($sum / $n, 1) : null, $n];
    }

    /** @return array{0: int, 1: int} */
    private function receiptQuality(Company $company): array
    {
        $rows = $this->em->createQuery('SELECT l.qcStatus s, COUNT(l.id) n FROM '.DocumentLine::class." l JOIN l.document d WHERE d.company = :c AND d.type = 'receipt' AND d.status = 'validated' GROUP BY l.qcStatus")->setParameter('c', $company)->getResult();
        $ok = 0;
        $all = 0;
        foreach ($rows as $r) {
            $all += (int) $r['n'];
            if ($r['s'] === 'accepted') {
                $ok += (int) $r['n'];
            }
        }

        return [$ok, $all];
    }

    /** @return list<array{0: string, 1: string, 2: \DateTimeImmutable, 3: int}> */
    private function lateOrders(Company $company): array
    {
        $today = new \DateTimeImmutable('today');
        $rows = [];
        foreach ($this->em->createQuery('SELECT d FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'purchase_order' AND d.status NOT IN ('draft','cancelled','received','refused') AND d.deliveryDate IS NOT NULL AND d.deliveryDate < :t ORDER BY d.deliveryDate ASC")->setParameter('c', $company)->setParameter('t', $today)->getResult() as $d) {
            $rows[] = [$d->number, $d->thirdParty?->name ?? '', $d->deliveryDate, (int) $d->deliveryDate->diff($today)->format('%a')];
        }

        return $rows;
    }

    /** @return array{count: int, revenue: float, discount: float, variance: float, badSessions: int, credits: int, sessions: list<array<int, mixed>>} */
    private function posFigures(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $r = $this->em->createQuery('SELECT COUNT(d.id) n, COALESCE(SUM(d.totalBase), 0) s, COALESCE(SUM(d.discountTotal), 0) dd FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'invoice' AND d.cashSession IS NOT NULL AND d.status IN ('validated','partially_paid','paid') AND d.issueDate >= :f AND d.issueDate < :t")->setParameters(['c' => $company, 'f' => $from, 't' => $to])->getSingleResult();
        $credits = (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.CommercialDocument::class." d WHERE d.company = :c AND d.type = 'credit_note' AND d.status = 'validated' AND d.issueDate >= :f AND d.issueDate < :t")->setParameters(['c' => $company, 'f' => $from, 't' => $to])->getSingleScalarResult();
        $variance = 0.0;
        $bad = 0;
        $rows = [];
        foreach ($this->em->createQuery('SELECT s FROM '.CashSession::class." s WHERE s.company = :c AND s.status = 'closed' AND s.openedAt >= :f ORDER BY s.openedAt DESC")->setParameter('c', $company)->setParameter('f', $from)->getResult() as $s) {
            $v = (float) $s->getVariance();
            $variance += $v;
            if (abs($v) > AmountService::tolerance($company)) {
                ++$bad;
            }
            $rows[] = [$s->openedAt, $s->openedBy?->name ?? '—', (float) $s->expectedCash, (float) $s->countedCash, $v];
        }

        return ['count' => (int) $r['n'], 'revenue' => (float) $r['s'], 'discount' => (float) $r['dd'], 'variance' => $variance, 'badSessions' => $bad, 'credits' => $credits, 'sessions' => array_slice($rows, 0, 10)];
    }

    /** @return array{0: ?float, 1: int} */
    private function opportunityDuration(Company $company): array
    {
        $sum = 0;
        $n = 0;
        foreach ($this->em->getRepository(Opportunity::class)->findBy(['company' => $company, 'stage' => 'won']) as $o) {
            $sum += (int) $o->createdAt->diff($o->updatedAt)->format('%a');
            ++$n;
        }

        return [$n ? round($sum / $n, 1) : null, $n];
    }

    /** @return list<array{0: string, 1: string, 2: float, 3: \DateTimeImmutable}> */
    private function staleOpportunities(Company $company, int $days, ?User $scope): array
    {
        $lim = new \DateTimeImmutable('today -'.$days.' days');
        $qb = $this->em->createQueryBuilder()->select('o')->from(Opportunity::class, 'o')->andWhere('o.company = :c')->andWhere("o.stage NOT IN ('won','lost')")->andWhere('o.createdAt < :lim')
            ->andWhere('NOT EXISTS (SELECT a.id FROM '.Activity::class.' a WHERE a.opportunity = o AND (a.createdAt >= :lim OR a.completedAt >= :lim OR a.dueAt >= :lim))')
            ->setParameter('c', $company)->setParameter('lim', $lim)->orderBy('o.amount', 'DESC');
        if ($scope) {
            $qb->andWhere('o.owner = :me')->setParameter('me', $scope);
        }
        $rows = [];
        foreach ($qb->getQuery()->getResult() as $o) {
            $rows[] = [$o->title ?? ('#'.$o->id), Opportunity::STAGES[$o->stage]['label'] ?? $o->stage, (float) $o->amount, $o->updatedAt];
        }

        return $rows;
    }
}
