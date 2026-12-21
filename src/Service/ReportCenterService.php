<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\StockTransfer;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Centre de rapports : rapports multicritères regroupés en blocs Vente / Achat / Transfert / Stock.
 * Chaque rapport renvoie ['columns' => [[label, format]], 'rows' => list<list<scalar>>, 'totals' => ?list<scalar>].
 * Formats de colonne : text | int | qty | money | pct.
 */
class ReportCenterService
{
    public const BLOCKS = [
        'sales' => ['label' => 'Vente', 'icon' => 'shopping-cart'],
        'purchase' => ['label' => 'Achat', 'icon' => 'shopping-bag'],
        'transfer' => ['label' => 'Transfert', 'icon' => 'arrow-left-right'],
        'stock' => ['label' => 'Stock', 'icon' => 'boxes'],
    ];

    public const GROUPS_SALES = ['month' => 'Mois', 'customer' => 'Client', 'product' => 'Article', 'category' => 'Catégorie', 'brand' => 'Marque', 'owner' => 'Commercial', 'warehouse' => 'Dépôt', 'document' => 'Facture (détail)'];
    public const GROUPS_PURCHASE = ['month' => 'Mois', 'supplier' => 'Fournisseur', 'product' => 'Article', 'category' => 'Catégorie', 'brand' => 'Marque', 'warehouse' => 'Dépôt', 'document' => 'Document (détail)'];
    public const GROUPS_TRANSFER = ['month' => 'Mois', 'from' => 'Dépôt source', 'to' => 'Dépôt destination', 'route' => 'Trajet', 'product' => 'Article', 'status' => 'Statut', 'transfer' => 'Transfert (détail)'];
    public const GROUPS_STOCK = ['warehouse' => 'Dépôt', 'category' => 'Catégorie', 'brand' => 'Marque', 'product' => 'Article'];
    public const GROUPS_MOVE = ['detail' => 'Détail des mouvements', 'type' => 'Type', 'product' => 'Article', 'warehouse' => 'Dépôt', 'month' => 'Mois', 'user' => 'Utilisateur'];

    /** @return array<string, array{block: string, label: string, desc: string, groups: array<string,string>, defaultGroup: string, filters: list<string>, period: bool, perm: string}> */
    public static function reports(): array
    {
        return [
            'sales_revenue' => ['block' => 'sales', 'label' => 'Chiffre d’affaires multicritère', 'desc' => 'CA facturé net des avoirs, par mois, client, article, catégorie, marque, commercial ou dépôt.', 'groups' => self::GROUPS_SALES, 'defaultGroup' => 'month', 'filters' => ['party', 'category', 'product', 'brand', 'owner', 'warehouse'], 'period' => true, 'perm' => 'report.view'],
            'sales_profit' => ['block' => 'sales', 'label' => 'Bénéfice (marge)', 'desc' => 'Marge brute = CA HT − coût moyen des articles vendus, avec taux de marge.', 'groups' => self::GROUPS_SALES, 'defaultGroup' => 'product', 'filters' => ['party', 'category', 'product', 'brand', 'owner', 'warehouse'], 'period' => true, 'perm' => 'report.view'],
            'purchases' => ['block' => 'purchase', 'label' => 'Achats multicritère', 'desc' => 'Achats commandés (bons de commande confirmés) ou réceptionnés, par fournisseur, article, catégorie…', 'groups' => self::GROUPS_PURCHASE, 'defaultGroup' => 'supplier', 'filters' => ['party', 'category', 'product', 'brand', 'warehouse', 'source'], 'period' => true, 'perm' => 'report.view'],
            'transfers' => ['block' => 'transfer', 'label' => 'Transferts inter-dépôts', 'desc' => 'Quantités demandées, expédiées, reçues et perdues, valorisées au coût moyen.', 'groups' => self::GROUPS_TRANSFER, 'defaultGroup' => 'route', 'filters' => ['product', 'category', 'from', 'to', 'status'], 'period' => true, 'perm' => 'report.view'],
            'stock_status' => ['block' => 'stock', 'label' => 'État du stock', 'desc' => 'Physique, réservé, bloqué et disponible par dépôt, catégorie, marque ou article.', 'groups' => self::GROUPS_STOCK, 'defaultGroup' => 'warehouse', 'filters' => ['category', 'product', 'brand', 'warehouse'], 'period' => false, 'perm' => 'report.view'],
            'stock_capital' => ['block' => 'stock', 'label' => 'Capital de stock', 'desc' => 'Valeur immobilisée au coût moyen, au dernier coût d’achat et à la vente, avec marge potentielle.', 'groups' => self::GROUPS_STOCK, 'defaultGroup' => 'category', 'filters' => ['category', 'product', 'brand', 'warehouse'], 'period' => false, 'perm' => 'report.view'],
            'stock_movements' => ['block' => 'stock', 'label' => 'Mouvements de stock', 'desc' => 'Entrées et sorties par type, article, dépôt, mois ou utilisateur ; détail limité à 1 000 lignes.', 'groups' => self::GROUPS_MOVE, 'defaultGroup' => 'type', 'filters' => ['category', 'product', 'warehouse', 'mtype'], 'period' => true, 'perm' => 'report.view'],
        ];
    }

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param array<string, mixed> $f from, to (DateTimeImmutable), group, party, category, product, brand, owner, warehouse, from, to, status, source, mtype
     *
     * @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string}
     */
    public function run(string $key, Company $company, array $f, ?User $scope = null): array
    {
        return match ($key) {
            'sales_revenue' => $this->sales($company, $f, $scope, false),
            'sales_profit' => $this->sales($company, $f, $scope, true),
            'purchases' => $this->purchases($company, $f),
            'transfers' => $this->transfers($company, $f),
            'stock_status' => $this->stock($company, $f, false),
            'stock_capital' => $this->stock($company, $f, true),
            'stock_movements' => $this->movements($company, $f),
            default => throw new \InvalidArgumentException('Rapport inconnu.'),
        };
    }

    private function id(mixed $v): int
    {
        return (int) $v;
    }

    /** @param array<string, array<string, mixed>> $acc */
    private function addTo(array &$acc, string $k, string $label, array $vals): void
    {
        if (!isset($acc[$k])) {
            $acc[$k] = ['label' => $label] + array_fill_keys(array_keys($vals), 0.0);
        }
        foreach ($vals as $n => $v) {
            $acc[$k][$n] += $v;
        }
    }

    /** @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string} */
    private function sales(Company $company, array $f, ?User $scope, bool $profit): array
    {
        $qb = $this->em->createQueryBuilder()->select('d', 'l', 'p', 't', 'o', 'w')->from(CommercialDocument::class, 'd')
            ->join('d.lines', 'l')->leftJoin('l.product', 'p')->leftJoin('d.thirdParty', 't')->leftJoin('d.owner', 'o')->leftJoin('d.warehouse', 'w')
            ->andWhere('d.company = :c')->andWhere('d.type IN (:t)')->andWhere('d.status IN (:s)')->andWhere("d.invoiceKind = 'standard'")
            ->andWhere('d.issueDate >= :f')->andWhere('d.issueDate < :to')
            ->setParameter('c', $company)->setParameter('t', ['invoice', 'credit_note'])->setParameter('s', ['validated', 'partially_paid', 'paid'])
            ->setParameter('f', $f['from'])->setParameter('to', $f['to']->modify('+1 day'));
        if ($f['party']) {
            $qb->andWhere('t.id = :party')->setParameter('party', $this->id($f['party']));
        }
        if ($f['owner']) {
            $qb->andWhere('o.id = :owner')->setParameter('owner', $this->id($f['owner']));
        }
        if ($f['warehouse']) {
            $qb->andWhere('w.id = :wh')->setParameter('wh', $this->id($f['warehouse']));
        }
        if ($scope) {
            $qb->andWhere('d.owner = :me')->setParameter('me', $scope);
        }
        $acc = [];
        $docs = [];
        foreach ($qb->getQuery()->getResult() as $d) {
            $sign = $d->type === 'credit_note' ? -1 : 1;
            $rate = $d->getRate();
            foreach ($d->lines as $l) {
                if (($f['product'] && $l->product?->id !== $this->id($f['product'])) || ($f['category'] && $l->product?->category !== $f['category']) || ($f['brand'] && $l->product?->brand?->id !== $this->id($f['brand']))) {
                    continue;
                }
                $ht = $sign * (float) $l->totalHt * $rate;
                $ttc = $sign * (float) $l->totalTtc * $rate;
                $cost = ($l->product && $l->product->isStockable() && $l->lineKind !== 'shipping') ? $sign * (float) $l->quantity * (float) ($l->product->avgCost ?: $l->product->purchaseCost) : 0.0;
                [$k, $label] = match ($f['group']) {
                    'customer' => [(string) ($d->thirdParty?->id ?? 0), $d->thirdParty?->name ?? '—'],
                    'product' => [(string) ($l->product?->id ?? 'x'), $l->product ? $l->product->sku.' — '.$l->product->name : 'Lignes libres'],
                    'category' => [$l->product?->category ?: '-', $l->product?->category ?: 'Sans catégorie'],
                    'brand' => [(string) ($l->product?->brand?->id ?? 0), $l->product?->brand?->name ?? 'Sans marque'],
                    'owner' => [(string) ($d->owner?->id ?? 0), $d->owner?->name ?? 'Non assigné'],
                    'warehouse' => [(string) ($d->warehouse?->id ?? 0), $d->warehouse?->name ?? '—'],
                    'document' => [(string) $d->id, $d->number.' · '.($d->thirdParty?->name ?? '')],
                    default => [$d->issueDate->format('Y-m'), $d->issueDate->format('m/Y')],
                };
                $this->addTo($acc, $k, $label, ['qty' => $sign * (float) $l->quantity, 'ht' => $ht, 'ttc' => $ttc, 'cost' => $cost]);
                $docs[$k][$d->id] = ($docs[$k][$d->id] ?? 0) + 0;
            }
        }
        ksort($acc);
        if ($f['group'] !== 'month') {
            uasort($acc, static fn ($a, $b) => $b['ht'] <=> $a['ht']);
        }
        $rows = [];
        $tot = ['n' => 0, 'qty' => 0.0, 'ht' => 0.0, 'ttc' => 0.0, 'cost' => 0.0];
        foreach ($acc as $k => $a) {
            $n = count($docs[$k] ?? []);
            $margin = $a['ht'] - $a['cost'];
            $rows[] = $profit
                ? [$a['label'], $n, $a['qty'], $a['ht'], $a['cost'], $margin, $a['ht'] > 0.004 ? $margin / $a['ht'] * 100 : null]
                : [$a['label'], $n, $a['qty'], $a['ht'], $a['ttc'], 0.0];
            $tot['n'] += $n;
            $tot['qty'] += $a['qty'];
            $tot['ht'] += $a['ht'];
            $tot['ttc'] += $a['ttc'];
            $tot['cost'] += $a['cost'];
        }
        if ($profit) {
            $m = $tot['ht'] - $tot['cost'];

            return ['columns' => [['Critère', 'text'], ['Pièces', 'int'], ['Quantité', 'qty'], ['CA HT', 'money'], ['Coût des ventes', 'money'], ['Bénéfice', 'money'], ['Taux de marge %', 'pct']], 'rows' => $rows, 'totals' => ['Total', null, $tot['qty'], $tot['ht'], $tot['cost'], $m, $tot['ht'] > 0.004 ? $m / $tot['ht'] * 100 : null], 'note' => 'Coût = coût moyen actuel de l’article ; avoirs déduits.'];
        }
        foreach ($rows as &$r) {
            $r[5] = $tot['ht'] > 0.004 ? $r[3] / $tot['ht'] * 100 : null;
        }

        return ['columns' => [['Critère', 'text'], ['Pièces', 'int'], ['Quantité', 'qty'], ['CA HT', 'money'], ['CA TTC', 'money'], ['Part du CA %', 'pct']], 'rows' => $rows, 'totals' => ['Total', null, $tot['qty'], $tot['ht'], $tot['ttc'], 100.0], 'note' => 'Factures validées moins avoirs validés, converties dans la devise de la société.'];
    }

    /** @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string} */
    private function purchases(Company $company, array $f): array
    {
        $received = ($f['source'] ?? 'order') === 'receipt';
        $qb = $this->em->createQueryBuilder()->select('d', 'l', 'p', 't', 'w')->from(CommercialDocument::class, 'd')
            ->join('d.lines', 'l')->leftJoin('l.product', 'p')->leftJoin('d.thirdParty', 't')->leftJoin('d.warehouse', 'w')
            ->andWhere('d.company = :c')->andWhere('d.type = :t')->andWhere('d.status NOT IN (:s)')
            ->andWhere('d.issueDate >= :f')->andWhere('d.issueDate < :to')
            ->setParameter('c', $company)->setParameter('t', $received ? 'receipt' : 'purchase_order')->setParameter('s', $received ? ['draft', 'cancelled'] : ['draft', 'cancelled', 'refused'])
            ->setParameter('f', $f['from'])->setParameter('to', $f['to']->modify('+1 day'));
        if ($f['party']) {
            $qb->andWhere('t.id = :party')->setParameter('party', $this->id($f['party']));
        }
        if ($f['warehouse']) {
            $qb->andWhere('w.id = :wh')->setParameter('wh', $this->id($f['warehouse']));
        }
        $acc = [];
        $docs = [];
        foreach ($qb->getQuery()->getResult() as $d) {
            $rate = $d->getRate();
            foreach ($d->lines as $l) {
                if (($f['product'] && $l->product?->id !== $this->id($f['product'])) || ($f['category'] && $l->product?->category !== $f['category']) || ($f['brand'] && $l->product?->brand?->id !== $this->id($f['brand']))) {
                    continue;
                }
                [$k, $label] = match ($f['group']) {
                    'product' => [(string) ($l->product?->id ?? 'x'), $l->product ? $l->product->sku.' — '.$l->product->name : 'Lignes libres'],
                    'category' => [$l->product?->category ?: '-', $l->product?->category ?: 'Sans catégorie'],
                    'brand' => [(string) ($l->product?->brand?->id ?? 0), $l->product?->brand?->name ?? 'Sans marque'],
                    'warehouse' => [(string) ($d->warehouse?->id ?? 0), $d->warehouse?->name ?? '—'],
                    'document' => [(string) $d->id, $d->number.' · '.($d->thirdParty?->name ?? '')],
                    'month' => [$d->issueDate->format('Y-m'), $d->issueDate->format('m/Y')],
                    default => [(string) ($d->thirdParty?->id ?? 0), $d->thirdParty?->name ?? '—'],
                };
                $ht = $received ? (float) $l->quantity * (float) $l->unitPrice * (1 - (float) $l->discountPercent / 100) * $rate : (float) $l->totalHt * $rate;
                $this->addTo($acc, $k, $label, ['qty' => (float) $l->quantity, 'ht' => $ht, 'ttc' => $received ? $ht : (float) $l->totalTtc * $rate]);
                $docs[$k][$d->id] = true;
            }
        }
        ksort($acc);
        if ($f['group'] !== 'month') {
            uasort($acc, static fn ($a, $b) => $b['ht'] <=> $a['ht']);
        }
        $rows = [];
        $tot = ['n' => 0, 'qty' => 0.0, 'ht' => 0.0, 'ttc' => 0.0];
        foreach ($acc as $k => $a) {
            $n = count($docs[$k] ?? []);
            $rows[] = [$a['label'], $n, $a['qty'], $a['ht'], $a['ttc'], $a['qty'] > 0.0005 ? $a['ht'] / $a['qty'] : null];
            $tot['n'] += $n;
            $tot['qty'] += $a['qty'];
            $tot['ht'] += $a['ht'];
            $tot['ttc'] += $a['ttc'];
        }

        return ['columns' => [['Critère', 'text'], ['Documents', 'int'], ['Quantité', 'qty'], ['Montant HT', 'money'], ['Montant TTC', 'money'], ['Prix moyen HT', 'money']], 'rows' => $rows, 'totals' => ['Total', null, $tot['qty'], $tot['ht'], $tot['ttc'], $tot['qty'] > 0.0005 ? $tot['ht'] / $tot['qty'] : null], 'note' => $received ? 'Source : bons de réception (valorisés au prix de la ligne).' : 'Source : bons de commande non brouillons ni annulés.'];
    }

    /** @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string} */
    private function transfers(Company $company, array $f): array
    {
        $qb = $this->em->createQueryBuilder()->select('tr', 'l', 'p', 'a', 'b')->from(StockTransfer::class, 'tr')
            ->join('tr.lines', 'l')->join('l.product', 'p')->leftJoin('tr.fromWarehouse', 'a')->leftJoin('tr.toWarehouse', 'b')
            ->andWhere('tr.company = :c')->andWhere("tr.status NOT IN ('draft','cancelled')")->andWhere('tr.createdAt >= :f')->andWhere('tr.createdAt < :to')
            ->setParameter('c', $company)->setParameter('f', $f['from'])->setParameter('to', $f['to']->modify('+1 day'));
        if ($f['from_wh'] ?? null) {
            $qb->andWhere('a.id = :a')->setParameter('a', $this->id($f['from_wh']));
        }
        if ($f['to_wh'] ?? null) {
            $qb->andWhere('b.id = :b')->setParameter('b', $this->id($f['to_wh']));
        }
        if ($f['status']) {
            $qb->andWhere('tr.status = :st')->setParameter('st', $f['status']);
        }
        $acc = [];
        $docs = [];
        foreach ($qb->getQuery()->getResult() as $tr) {
            foreach ($tr->lines as $l) {
                if (($f['product'] && $l->product?->id !== $this->id($f['product'])) || ($f['category'] && $l->product?->category !== $f['category'])) {
                    continue;
                }
                [$k, $label] = match ($f['group']) {
                    'from' => [(string) $tr->fromWarehouse?->id, $tr->fromWarehouse?->name ?? '—'],
                    'to' => [(string) $tr->toWarehouse?->id, $tr->toWarehouse?->name ?? '—'],
                    'product' => [(string) $l->product->id, $l->product->sku.' — '.$l->product->name],
                    'status' => [$tr->status, $tr->getStatusLabel()],
                    'transfer' => [(string) $tr->id, $tr->reference.' · '.($tr->fromWarehouse?->name ?? '').' → '.($tr->toWarehouse?->name ?? '')],
                    'month' => [$tr->createdAt->format('Y-m'), $tr->createdAt->format('m/Y')],
                    default => [$tr->fromWarehouse?->id.'>'.$tr->toWarehouse?->id, ($tr->fromWarehouse?->name ?? '—').' → '.($tr->toWarehouse?->name ?? '—')],
                };
                $cost = (float) ($l->product->avgCost ?: $l->product->purchaseCost);
                $this->addTo($acc, $k, $label, ['asked' => (float) $l->quantity, 'shipped' => (float) $l->quantityShipped, 'received' => (float) $l->quantityReceived, 'lost' => (float) $l->quantityLost, 'value' => (float) $l->quantityShipped * $cost]);
                $docs[$k][$tr->id] = true;
            }
        }
        ksort($acc);
        $rows = [];
        $tot = ['n' => 0, 'asked' => 0.0, 'shipped' => 0.0, 'received' => 0.0, 'lost' => 0.0, 'value' => 0.0];
        foreach ($acc as $k => $a) {
            $n = count($docs[$k]);
            $rows[] = [$a['label'], $n, $a['asked'], $a['shipped'], $a['received'], $a['lost'], $a['shipped'] - $a['received'] - $a['lost'], $a['value']];
            foreach (['asked', 'shipped', 'received', 'lost', 'value'] as $x) {
                $tot[$x] += $a[$x];
            }
            $tot['n'] += $n;
        }

        return ['columns' => [['Critère', 'text'], ['Transferts', 'int'], ['Qté demandée', 'qty'], ['Qté expédiée', 'qty'], ['Qté reçue', 'qty'], ['Qté perdue', 'qty'], ['En transit', 'qty'], ['Valeur expédiée', 'money']], 'rows' => $rows, 'totals' => ['Total', null, $tot['asked'], $tot['shipped'], $tot['received'], $tot['lost'], $tot['shipped'] - $tot['received'] - $tot['lost'], $tot['value']], 'note' => 'Transferts non brouillons ni annulés, créés sur la période ; valeur au coût moyen actuel.'];
    }

    /** @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string} */
    private function stock(Company $company, array $f, bool $capital): array
    {
        $qb = $this->em->createQueryBuilder()->select('s', 'p', 'w')->from(StockLevel::class, 's')->join('s.product', 'p')->join('s.warehouse', 'w')
            ->andWhere('p.company = :c')->setParameter('c', $company);
        if ($f['warehouse']) {
            $qb->andWhere('w.id = :wh')->setParameter('wh', $this->id($f['warehouse']));
        }
        if ($f['product']) {
            $qb->andWhere('p.id = :p')->setParameter('p', $this->id($f['product']));
        }
        if ($f['category']) {
            $qb->andWhere('p.category = :cat')->setParameter('cat', $f['category']);
        }
        if ($f['brand']) {
            $qb->andWhere('IDENTITY(p.brand) = :br')->setParameter('br', $this->id($f['brand']));
        }
        $acc = [];
        foreach ($qb->getQuery()->getResult() as $s) {
            $p = $s->product;
            [$k, $label] = match ($f['group']) {
                'category' => [$p->category ?: '-', $p->category ?: 'Sans catégorie'],
                'brand' => [(string) ($p->brand?->id ?? 0), $p->brand?->name ?? 'Sans marque'],
                'product' => [(string) $p->id, $p->sku.' — '.$p->name],
                default => [(string) $s->warehouse->id, $s->warehouse->name],
            };
            $q = $s->getQuantityFloat();
            $this->addTo($acc, $k, $label, [
                'qty' => $q, 'reserved' => (float) $s->reserved, 'blocked' => (float) $s->blocked,
                'avg' => $q * (float) ($p->avgCost ?: $p->purchaseCost), 'buy' => $q * (float) $p->purchaseCost, 'sale' => $q * (float) $p->salePrice,
            ]);
        }
        ksort($acc);
        $rows = [];
        $t = array_fill_keys(['qty', 'reserved', 'blocked', 'avg', 'buy', 'sale'], 0.0);
        foreach ($acc as $a) {
            $avail = $a['qty'] - $a['reserved'] - $a['blocked'];
            $rows[] = $capital ? [$a['label'], $a['qty'], $a['avg'], $a['buy'], $a['sale'], $a['sale'] - $a['avg'], $a['avg'] > 0.004 ? ($a['sale'] - $a['avg']) / $a['avg'] * 100 : null] : [$a['label'], $a['qty'], $a['reserved'], $a['blocked'], $avail, $a['avg']];
            foreach ($t as $x => $_) {
                $t[$x] += $a[$x];
            }
        }
        if ($capital) {
            return ['columns' => [['Critère', 'text'], ['Quantité', 'qty'], ['Capital (coût moyen)', 'money'], ['Valeur d’achat', 'money'], ['Valeur de vente', 'money'], ['Marge potentielle', 'money'], ['Marge / coût %', 'pct']], 'rows' => $rows, 'totals' => ['Total', $t['qty'], $t['avg'], $t['buy'], $t['sale'], $t['sale'] - $t['avg'], $t['avg'] > 0.004 ? ($t['sale'] - $t['avg']) / $t['avg'] * 100 : null], 'note' => 'Situation actuelle du stock (hors période). Le capital est la valeur immobilisée au coût moyen pondéré.'];
        }

        return ['columns' => [['Critère', 'text'], ['Physique', 'qty'], ['Réservé', 'qty'], ['Bloqué', 'qty'], ['Disponible', 'qty'], ['Valeur (coût moyen)', 'money']], 'rows' => $rows, 'totals' => ['Total', $t['qty'], $t['reserved'], $t['blocked'], $t['qty'] - $t['reserved'] - $t['blocked'], $t['avg']], 'note' => 'Situation actuelle du stock (hors période).'];
    }

    /** @return array{columns: list<array{0: string, 1: string}>, rows: list<list<mixed>>, totals: ?list<mixed>, note: ?string} */
    private function movements(Company $company, array $f): array
    {
        $qb = $this->em->createQueryBuilder()->select('m', 'p', 'w', 'u')->from(StockMovement::class, 'm')->join('m.product', 'p')->join('m.warehouse', 'w')->leftJoin('m.createdBy', 'u')
            ->andWhere('m.company = :c')->andWhere('m.createdAt >= :f')->andWhere('m.createdAt < :to')
            ->setParameter('c', $company)->setParameter('f', $f['from'])->setParameter('to', $f['to']->modify('+1 day'))->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC');
        if ($f['warehouse']) {
            $qb->andWhere('w.id = :wh')->setParameter('wh', $this->id($f['warehouse']));
        }
        if ($f['product']) {
            $qb->andWhere('p.id = :p')->setParameter('p', $this->id($f['product']));
        }
        if ($f['category']) {
            $qb->andWhere('p.category = :cat')->setParameter('cat', $f['category']);
        }
        if ($f['mtype'] && isset(StockMovement::TYPE_LABELS[$f['mtype']])) {
            $qb->andWhere('m.type = :mt')->setParameter('mt', $f['mtype']);
        }
        if ($f['group'] === 'detail') {
            $rows = [];
            $in = $out = $val = 0.0;
            foreach ($qb->setMaxResults(1000)->getQuery()->getResult() as $m) {
                $q = (float) $m->quantity;
                $v = $q * (float) $m->unitCost;
                $rows[] = [$m->createdAt->format('d/m/Y H:i'), $m->getTypeLabel(), $m->product->sku.' — '.$m->product->name, $m->warehouse->name, $q, (float) $m->unitCost, $v, (string) $m->reference, $m->createdBy?->name ?? ''];
                $q > 0 ? $in += $q : $out += $q;
                $val += $v;
            }

            return ['columns' => [['Date', 'text'], ['Type', 'text'], ['Article', 'text'], ['Dépôt', 'text'], ['Quantité', 'qty'], ['Coût unitaire', 'money'], ['Valeur', 'money'], ['Référence', 'text'], ['Utilisateur', 'text']], 'rows' => $rows, 'totals' => ['Total', '', '', '', $in + $out, null, $val, '', ''], 'note' => sprintf('Entrées %s · sorties %s (1 000 lignes max).', number_format($in, 2, ',', ' '), number_format(abs($out), 2, ',', ' '))];
        }
        $acc = [];
        foreach ($qb->getQuery()->getResult() as $m) {
            $q = (float) $m->quantity;
            [$k, $label] = match ($f['group']) {
                'product' => [(string) $m->product->id, $m->product->sku.' — '.$m->product->name],
                'warehouse' => [(string) $m->warehouse->id, $m->warehouse->name],
                'month' => [$m->createdAt->format('Y-m'), $m->createdAt->format('m/Y')],
                'user' => [(string) ($m->createdBy?->id ?? 0), $m->createdBy?->name ?? 'Système'],
                default => [$m->type, $m->getTypeLabel()],
            };
            $this->addTo($acc, $k, $label, ['n' => 1.0, 'in' => max(0.0, $q), 'out' => max(0.0, -$q), 'val' => $q * (float) $m->unitCost]);
        }
        ksort($acc);
        $rows = [];
        $t = ['n' => 0.0, 'in' => 0.0, 'out' => 0.0, 'val' => 0.0];
        foreach ($acc as $a) {
            $rows[] = [$a['label'], (int) $a['n'], $a['in'], $a['out'], $a['in'] - $a['out'], $a['val']];
            foreach ($t as $x => $_) {
                $t[$x] += $a[$x];
            }
        }

        return ['columns' => [['Critère', 'text'], ['Mouvements', 'int'], ['Entrées', 'qty'], ['Sorties', 'qty'], ['Solde', 'qty'], ['Valeur nette', 'money']], 'rows' => $rows, 'totals' => ['Total', (int) $t['n'], $t['in'], $t['out'], $t['in'] - $t['out'], $t['val']], 'note' => null];
    }
}
