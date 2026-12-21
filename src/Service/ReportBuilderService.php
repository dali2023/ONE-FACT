<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Générateur d'états paramétrables : choix du jeu de données, des colonnes, des filtres,
 * d'un regroupement (comptage + totaux des colonnes numériques) et du tri.
 * Les résultats sont des lignes plates réutilisables par les exports (CSV, XLSX, PDF).
 */
class ReportBuilderService
{
    public const MAX_ROWS = 5000;

    public const OPERATORS = [
        'eq' => 'est égal à', 'neq' => 'est différent de', 'contains' => 'contient',
        'gt' => 'supérieur à', 'gte' => 'supérieur ou égal à', 'lt' => 'inférieur à', 'lte' => 'inférieur ou égal à',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessService $access,
        private readonly PermissionService $permissions,
        private readonly InvoiceService $invoices,
    ) {
    }

    /**
     * @return array<string, array{label: string, permission: string, fields: array<string, array{label: string, type: string}>}>
     */
    public function datasets(?User $user = null): array
    {
        $out = [];
        foreach ($this->definitions() as $key => $def) {
            if ($user && !$this->permissions->can($user, $def['permission'])) {
                continue;
            }
            $out[$key] = ['label' => $def['label'], 'permission' => $def['permission'], 'fields' => array_map(static fn (array $f) => ['label' => $f['label'], 'type' => $f['type']], $def['fields'])];
        }

        return $out;
    }

    /**
     * @param array{dataset?: string, columns?: list<string>, filters?: list<array{field?: string, op?: string, value?: string}>, groupBy?: ?string, sortBy?: ?string, sortDir?: string} $spec
     *
     * @return array{headers: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals: array<string, float>, grouped: bool, truncated: bool, count: int}
     */
    public function run(array $spec, Company $company, User $user): array
    {
        $defs = $this->definitions();
        $dataset = (string) ($spec['dataset'] ?? '');
        if (!isset($defs[$dataset])) {
            throw new \DomainException('Jeu de données inconnu.');
        }
        $def = $defs[$dataset];
        if (!$this->permissions->can($user, $def['permission'])) {
            throw new \DomainException('Vous n’avez pas accès à ce jeu de données.');
        }
        $fields = $def['fields'];
        $columns = array_values(array_filter((array) ($spec['columns'] ?? []), static fn ($c) => isset($fields[$c])));
        if (!$columns) {
            $columns = array_slice(array_keys($fields), 0, 6);
        }
        $groupBy = isset($spec['groupBy'], $fields[$spec['groupBy']]) ? (string) $spec['groupBy'] : null;
        $filters = [];
        foreach ((array) ($spec['filters'] ?? []) as $f) {
            $field = (string) ($f['field'] ?? '');
            $op = (string) ($f['op'] ?? '');
            $value = trim((string) ($f['value'] ?? ''));
            if (isset($fields[$field], self::OPERATORS[$op]) && $value !== '') {
                $filters[] = ['field' => $field, 'op' => $op, 'value' => $value];
            }
        }

        $scope = $this->access->isScopedToOwn($user) ? $user : null;
        $rows = [];
        $truncated = false;
        foreach ($def['load']($company, $scope) as $entity) {
            $row = [];
            foreach ($fields as $key => $field) {
                $row[$key] = $field['get']($entity);
            }
            foreach ($filters as $f) {
                if (!$this->matches($row[$f['field']], $f['op'], $f['value'], $fields[$f['field']]['type'])) {
                    continue 2;
                }
            }
            if (count($rows) >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $rows[] = $row;
        }

        $sortBy = isset($spec['sortBy'], $fields[$spec['sortBy']]) ? (string) $spec['sortBy'] : null;
        $dir = ($spec['sortDir'] ?? 'asc') === 'desc' ? -1 : 1;
        $numeric = array_values(array_filter($columns, static fn ($c) => in_array($fields[$c]['type'], ['number', 'money'], true) && $c !== $groupBy));

        if ($groupBy !== null) {
            $groups = [];
            foreach ($rows as $row) {
                $k = (string) $row[$groupBy];
                $groups[$k] ??= [$groupBy => $row[$groupBy], '_count' => 0] + array_fill_keys($numeric, 0.0);
                ++$groups[$k]['_count'];
                foreach ($numeric as $c) {
                    $groups[$k][$c] += (float) $row[$c];
                }
            }
            $rows = array_values($groups);
            $headers = [['key' => $groupBy, 'label' => $fields[$groupBy]['label'], 'type' => $fields[$groupBy]['type']], ['key' => '_count', 'label' => 'Nombre de lignes', 'type' => 'number']];
            foreach ($numeric as $c) {
                $headers[] = ['key' => $c, 'label' => str_starts_with($fields[$c]['label'], 'Total') ? $fields[$c]['label'] : 'Total '.mb_strtolower($fields[$c]['label']), 'type' => $fields[$c]['type']];
            }
            $sortKey = ($sortBy !== null && in_array($sortBy, array_column($headers, 'key'), true)) ? $sortBy : $groupBy;
        } else {
            $headers = array_map(static fn (string $c) => ['key' => $c, 'label' => $fields[$c]['label'], 'type' => $fields[$c]['type']], $columns);
            $sortKey = $sortBy;
        }
        if ($sortKey !== null) {
            usort($rows, static fn (array $a, array $b) => $dir * self::compare($a[$sortKey] ?? null, $b[$sortKey] ?? null));
        }

        $totals = [];
        foreach ($headers as $h) {
            if (in_array($h['type'], ['number', 'money'], true) && $h['key'] !== $groupBy) {
                $totals[$h['key']] = round(array_sum(array_map(static fn (array $r) => (float) ($r[$h['key']] ?? 0), $rows)), 3);
            }
        }

        return ['headers' => $headers, 'rows' => $rows, 'totals' => $totals, 'grouped' => $groupBy !== null, 'truncated' => $truncated, 'count' => count($rows)];
    }

    private static function compare(mixed $a, mixed $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return strcasecmp((string) $a, (string) $b);
    }

    private function matches(mixed $actual, string $op, string $expected, string $type): bool
    {
        if ($op === 'contains') {
            return mb_stripos((string) $actual, $expected) !== false;
        }
        if (in_array($type, ['number', 'money'], true)) {
            if (!is_numeric(str_replace(',', '.', $expected))) {
                return false;
            }
            $a = (float) $actual;
            $e = (float) str_replace(',', '.', $expected);
            $cmp = round($a, 3) <=> round($e, 3);
        } else {
            $a = (string) $actual;
            $e = $type === 'date' ? $this->normalizeDate($expected) : $expected;
            $cmp = $type === 'text' ? strcasecmp($a, $e) : strcmp($a, $e);
        }

        return match ($op) {
            'eq' => $cmp === 0, 'neq' => $cmp !== 0, 'gt' => $cmp > 0, 'gte' => $cmp >= 0, 'lt' => $cmp < 0, 'lte' => $cmp <= 0,
            default => false,
        };
    }

    /** Accepte JJ/MM/AAAA ou AAAA-MM-JJ ; retourne AAAA-MM-JJ. */
    private function normalizeDate(string $v): string
    {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            return $m[3].'-'.$m[2].'-'.$m[1];
        }

        return $v;
    }

    private static function d(?\DateTimeInterface $d): ?string
    {
        return $d?->format('Y-m-d');
    }

    /**
     * @return array<string, array{label: string, permission: string, load: callable, fields: array<string, array{label: string, type: string, get: callable}>}>
     */
    private function definitions(): array
    {
        $docFields = [
            'number' => ['label' => 'Numéro', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->number],
            'type' => ['label' => 'Type', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->getTypeLabel()],
            'status' => ['label' => 'Statut', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->getStatusLabel()],
            'date' => ['label' => 'Date', 'type' => 'date', 'get' => fn (CommercialDocument $d) => self::d($d->issueDate)],
            'month' => ['label' => 'Mois', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->issueDate->format('Y-m')],
            'year' => ['label' => 'Année', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->issueDate->format('Y')],
            'dueDate' => ['label' => 'Échéance', 'type' => 'date', 'get' => fn (CommercialDocument $d) => self::d($d->dueDate)],
            'thirdParty' => ['label' => 'Tiers', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->thirdParty?->name ?? ''],
            'owner' => ['label' => 'Commercial', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->owner?->name ?? ''],
            'reference' => ['label' => 'Référence', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->reference ?? ''],
            'currency' => ['label' => 'Devise', 'type' => 'text', 'get' => fn (CommercialDocument $d) => $d->currency],
            'subtotal' => ['label' => 'Total HT', 'type' => 'money', 'get' => fn (CommercialDocument $d) => (float) $d->subtotal],
            'discountTotal' => ['label' => 'Remises', 'type' => 'money', 'get' => fn (CommercialDocument $d) => (float) $d->discountTotal],
            'taxTotal' => ['label' => 'TVA', 'type' => 'money', 'get' => fn (CommercialDocument $d) => (float) $d->taxTotal],
            'total' => ['label' => 'Total TTC', 'type' => 'money', 'get' => fn (CommercialDocument $d) => (float) $d->total],
            'balance' => ['label' => 'Solde dû (factures)', 'type' => 'money', 'get' => fn (CommercialDocument $d) => $d->type === 'invoice' && in_array($d->status, ['validated', 'partially_paid', 'paid'], true) ? $this->invoices->getBalance($d) : 0.0],
        ];
        $lineFields = [
            'docNumber' => ['label' => 'Document', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->number ?? ''],
            'docType' => ['label' => 'Type de document', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->getTypeLabel() ?? ''],
            'docStatus' => ['label' => 'Statut', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->getStatusLabel() ?? ''],
            'date' => ['label' => 'Date', 'type' => 'date', 'get' => fn (DocumentLine $l) => self::d($l->document?->issueDate)],
            'month' => ['label' => 'Mois', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->issueDate->format('Y-m') ?? ''],
            'thirdParty' => ['label' => 'Tiers', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->thirdParty?->name ?? ''],
            'owner' => ['label' => 'Commercial', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->document?->owner?->name ?? ''],
            'sku' => ['label' => 'Référence article', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->product?->sku ?? ''],
            'product' => ['label' => 'Article', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->product?->name ?? $l->designation],
            'category' => ['label' => 'Catégorie', 'type' => 'text', 'get' => fn (DocumentLine $l) => $l->product?->category ?? ''],
            'quantity' => ['label' => 'Quantité', 'type' => 'number', 'get' => fn (DocumentLine $l) => (float) $l->quantity],
            'unitPrice' => ['label' => 'Prix unitaire HT', 'type' => 'money', 'get' => fn (DocumentLine $l) => (float) $l->unitPrice],
            'discountPercent' => ['label' => 'Remise %', 'type' => 'number', 'get' => fn (DocumentLine $l) => (float) $l->discountPercent],
            'totalHt' => ['label' => 'Total HT', 'type' => 'money', 'get' => fn (DocumentLine $l) => (float) $l->totalHt],
            'totalTtc' => ['label' => 'Total TTC', 'type' => 'money', 'get' => fn (DocumentLine $l) => (float) $l->totalTtc],
        ];

        return [
            'documents' => [
                'label' => 'Documents commerciaux (devis, commandes, BL, factures, avoirs…)', 'permission' => 'report.view',
                'load' => fn (Company $c, ?User $scope) => $this->documents($c, $scope), 'fields' => $docFields,
            ],
            'lines' => [
                'label' => 'Lignes de documents (ventes par article, par catégorie…)', 'permission' => 'report.view',
                'load' => fn (Company $c, ?User $scope) => $this->lines($c, $scope), 'fields' => $lineFields,
            ],
            'payments' => [
                'label' => 'Règlements', 'permission' => 'finance.view',
                'load' => fn (Company $c, ?User $scope) => $scope ? [] : $this->em->getRepository(Payment::class)->findBy(['company' => $c], ['date' => 'DESC']),
                'fields' => [
                    'number' => ['label' => 'Numéro', 'type' => 'text', 'get' => fn (Payment $p) => $p->number],
                    'date' => ['label' => 'Date', 'type' => 'date', 'get' => fn (Payment $p) => self::d($p->date)],
                    'month' => ['label' => 'Mois', 'type' => 'text', 'get' => fn (Payment $p) => $p->date->format('Y-m')],
                    'thirdParty' => ['label' => 'Tiers', 'type' => 'text', 'get' => fn (Payment $p) => $p->thirdParty?->name ?? ''],
                    'method' => ['label' => 'Mode', 'type' => 'text', 'get' => fn (Payment $p) => Payment::METHODS[$p->method] ?? $p->method],
                    'reference' => ['label' => 'Référence', 'type' => 'text', 'get' => fn (Payment $p) => $p->reference ?? ''],
                    'status' => ['label' => 'Statut', 'type' => 'text', 'get' => fn (Payment $p) => Payment::STATUS_LABELS[$p->status] ?? $p->status],
                    'reconciled' => ['label' => 'Rapproché', 'type' => 'text', 'get' => fn (Payment $p) => $p->reconciled ? 'Oui' : 'Non'],
                    'amount' => ['label' => 'Montant', 'type' => 'money', 'get' => fn (Payment $p) => (float) $p->amount],
                    'refundedAmount' => ['label' => 'Remboursé', 'type' => 'money', 'get' => fn (Payment $p) => (float) $p->refundedAmount],
                ],
            ],
            'stock' => [
                'label' => 'Niveaux de stock (par article et dépôt)', 'permission' => 'stock.view',
                'load' => fn (Company $c, ?User $scope) => $this->em->createQueryBuilder()->select('s', 'p', 'w')->from(StockLevel::class, 's')->join('s.product', 'p')->join('s.warehouse', 'w')->andWhere('p.company = :c')->setParameter('c', $c)->getQuery()->getResult(),
                'fields' => [
                    'sku' => ['label' => 'Référence', 'type' => 'text', 'get' => fn (StockLevel $s) => $s->product->sku],
                    'product' => ['label' => 'Article', 'type' => 'text', 'get' => fn (StockLevel $s) => $s->product->name],
                    'category' => ['label' => 'Catégorie', 'type' => 'text', 'get' => fn (StockLevel $s) => $s->product->category ?? ''],
                    'variant' => ['label' => 'Variante', 'type' => 'text', 'get' => fn (StockLevel $s) => $s->variant?->getLabel() ?? ''],
                    'warehouse' => ['label' => 'Dépôt', 'type' => 'text', 'get' => fn (StockLevel $s) => $s->warehouse->name],
                    'quantity' => ['label' => 'Quantité physique', 'type' => 'number', 'get' => fn (StockLevel $s) => $s->getQuantityFloat()],
                    'reserved' => ['label' => 'Réservé', 'type' => 'number', 'get' => fn (StockLevel $s) => $s->getReservedFloat()],
                    'available' => ['label' => 'Disponible', 'type' => 'number', 'get' => fn (StockLevel $s) => $s->getAvailable()],
                    'minStock' => ['label' => 'Seuil minimum', 'type' => 'number', 'get' => fn (StockLevel $s) => (float) $s->product->minStock],
                    'value' => ['label' => 'Valeur du stock', 'type' => 'money', 'get' => fn (StockLevel $s) => round($s->getQuantityFloat() * $s->product->getValuationCost(), 2)],
                ],
            ],
            'movements' => [
                'label' => 'Mouvements de stock', 'permission' => 'stock.view',
                'load' => fn (Company $c, ?User $scope) => $this->em->getRepository(StockMovement::class)->findBy(['company' => $c], ['id' => 'DESC'], self::MAX_ROWS + 1),
                'fields' => [
                    'date' => ['label' => 'Date', 'type' => 'date', 'get' => fn (StockMovement $m) => self::d($m->createdAt)],
                    'month' => ['label' => 'Mois', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->createdAt->format('Y-m')],
                    'type' => ['label' => 'Type', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->type],
                    'sku' => ['label' => 'Référence', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->product?->sku ?? ''],
                    'product' => ['label' => 'Article', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->product?->name ?? ''],
                    'warehouse' => ['label' => 'Dépôt', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->warehouse?->name ?? ''],
                    'quantity' => ['label' => 'Quantité (±)', 'type' => 'number', 'get' => fn (StockMovement $m) => (float) $m->quantity],
                    'unitCost' => ['label' => 'Coût unitaire', 'type' => 'money', 'get' => fn (StockMovement $m) => (float) $m->unitCost],
                    'reference' => ['label' => 'Référence pièce', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->reference ?? ''],
                    'reason' => ['label' => 'Motif', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->reason ?? ''],
                    'user' => ['label' => 'Utilisateur', 'type' => 'text', 'get' => fn (StockMovement $m) => $m->createdBy?->name ?? ''],
                ],
            ],
            'products' => [
                'label' => 'Articles', 'permission' => 'product.view',
                'load' => fn (Company $c, ?User $scope) => $this->em->getRepository(Product::class)->findBy(['company' => $c], ['sku' => 'ASC']),
                'fields' => [
                    'sku' => ['label' => 'Référence', 'type' => 'text', 'get' => fn (Product $p) => $p->sku],
                    'name' => ['label' => 'Désignation', 'type' => 'text', 'get' => fn (Product $p) => $p->name],
                    'category' => ['label' => 'Catégorie', 'type' => 'text', 'get' => fn (Product $p) => $p->category ?? ''],
                    'type' => ['label' => 'Type', 'type' => 'text', 'get' => fn (Product $p) => $p->type],
                    'unit' => ['label' => 'Unité', 'type' => 'text', 'get' => fn (Product $p) => $p->unit],
                    'purchaseCost' => ['label' => 'Coût d’achat', 'type' => 'money', 'get' => fn (Product $p) => (float) $p->purchaseCost],
                    'salePrice' => ['label' => 'Prix de vente HT', 'type' => 'money', 'get' => fn (Product $p) => (float) $p->salePrice],
                    'taxRate' => ['label' => 'TVA %', 'type' => 'number', 'get' => fn (Product $p) => (float) $p->taxRate],
                    'minStock' => ['label' => 'Seuil minimum', 'type' => 'number', 'get' => fn (Product $p) => (float) $p->minStock],
                    'active' => ['label' => 'Actif', 'type' => 'text', 'get' => fn (Product $p) => $p->active ? 'Oui' : 'Non'],
                ],
            ],
            'thirdparties' => [
                'label' => 'Tiers (clients, prospects, fournisseurs)', 'permission' => 'thirdparty.view',
                'load' => fn (Company $c, ?User $scope) => $this->em->getRepository(ThirdParty::class)->findBy(['company' => $c] + ($scope ? ['owner' => $scope] : []), ['name' => 'ASC']),
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'text', 'get' => fn (ThirdParty $t) => $t->code],
                    'name' => ['label' => 'Nom', 'type' => 'text', 'get' => fn (ThirdParty $t) => $t->name],
                    'type' => ['label' => 'Type', 'type' => 'text', 'get' => fn (ThirdParty $t) => ThirdParty::TYPES[$t->type] ?? $t->type],
                    'status' => ['label' => 'Statut', 'type' => 'text', 'get' => fn (ThirdParty $t) => ThirdParty::STATUSES[$t->status] ?? $t->status],
                    'city' => ['label' => 'Ville', 'type' => 'text', 'get' => fn (ThirdParty $t) => $t->city ?? ''],
                    'category' => ['label' => 'Catégorie', 'type' => 'text', 'get' => fn (ThirdParty $t) => $t->category ?? ''],
                    'segment' => ['label' => 'Segment', 'type' => 'text', 'get' => fn (ThirdParty $t) => $t->segment ?? ''],
                    'paymentTerms' => ['label' => 'Délai de règlement (j)', 'type' => 'number', 'get' => fn (ThirdParty $t) => (float) $t->paymentTerms],
                    'creditLimit' => ['label' => 'Encours autorisé', 'type' => 'money', 'get' => fn (ThirdParty $t) => (float) $t->creditLimit],
                    'outstanding' => ['label' => 'Encours client', 'type' => 'money', 'get' => fn (ThirdParty $t) => $t->type === 'supplier' ? 0.0 : $this->invoices->getCustomerOutstanding($t)],
                ],
            ],
        ];
    }

    /** @return iterable<CommercialDocument> */
    private function documents(Company $company, ?User $scope): iterable
    {
        $qb = $this->em->createQueryBuilder()->select('d', 't', 'o')->from(CommercialDocument::class, 'd')
            ->leftJoin('d.thirdParty', 't')->leftJoin('d.owner', 'o')
            ->andWhere('d.company = :c')->setParameter('c', $company)->orderBy('d.issueDate', 'DESC')->addOrderBy('d.id', 'DESC');
        if ($scope) {
            $qb->andWhere('d.owner = :o')->setParameter('o', $scope);
        }

        return $qb->getQuery()->toIterable();
    }

    /** @return iterable<DocumentLine> */
    private function lines(Company $company, ?User $scope): iterable
    {
        $qb = $this->em->createQueryBuilder()->select('l', 'd', 't', 'p')->from(DocumentLine::class, 'l')
            ->join('l.document', 'd')->leftJoin('d.thirdParty', 't')->leftJoin('l.product', 'p')
            ->andWhere('d.company = :c')->setParameter('c', $company)->orderBy('d.issueDate', 'DESC')->addOrderBy('l.id', 'ASC');
        if ($scope) {
            $qb->andWhere('d.owner = :o')->setParameter('o', $scope);
        }

        return $qb->getQuery()->toIterable();
    }
}
