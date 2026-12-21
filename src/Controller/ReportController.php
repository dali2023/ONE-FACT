<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ReportController extends BaseController
{
    public const EXPORTS = ['ventes', 'clients', 'produits', 'stock', 'balance', 'commercial'];

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly InvoiceService $invoices,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/rapports', name: 'app_reports', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('report.view');
        $user = $this->currentUser();
        $company = $this->company();
        $today = new \DateTimeImmutable('today');

        $fromRaw = trim((string) $request->query->get('from', ''));
        $toRaw = trim((string) $request->query->get('to', ''));
        $to = $this->parseDate($toRaw) ?? $today;
        $from = $this->parseDate($fromRaw) ?? $today->modify('first day of -5 months');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        // Limite raisonnable de période (3 ans)
        if ($from < $to->modify('-3 years')) {
            $from = $to->modify('-3 years');
        }

        $export = (string) $request->query->get('export', '');
        if ($export !== '') {
            if (!$this->permissions->can($user, 'report.export')) {
                throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Vous n’avez pas la permission d’exporter les données.');
            }
            if (!in_array($export, self::EXPORTS, true)) {
                $export = 'ventes';
            }

            return $this->export($export, $user, $company, $from, $to);
        }

        $data = $this->buildReport($user, $company, $from, $to);

        return $this->renderPage('report/index.html.twig', $data + [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'exports' => self::EXPORTS,
            'canExport' => $this->permissions->can($user, 'report.export'),
        ], 'reports');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(User $user, \App\Entity\Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $today = new \DateTimeImmutable('today');
        $ownScope = $this->access->isScopedToOwn($user) ? $user : null;
        $canPurchase = $this->permissions->can($user, 'purchase.view');
        $canFinance = $this->permissions->can($user, 'finance.view');
        $canStock = $this->permissions->can($user, 'stock.view');

        // --- Factures et avoirs de la période ---
        $finQb = $this->em->createQueryBuilder()->select('d', 't', 'o', 'l', 'p')
            ->from(CommercialDocument::class, 'd')
            ->join('d.thirdParty', 't')->leftJoin('d.owner', 'o')->leftJoin('d.lines', 'l')->leftJoin('l.product', 'p')
            ->andWhere('d.company = :company')->andWhere('d.type IN (:types)')
            ->andWhere('d.status IN (:statuses)')
            ->andWhere('d.issueDate >= :from')->andWhere('d.issueDate <= :to')
            ->setParameter('company', $company)->setParameter('types', ['invoice', 'credit_note'])
            ->setParameter('statuses', ['validated', 'partially_paid', 'paid'])
            ->setParameter('from', $from)->setParameter('to', $to)
            ->orderBy('d.issueDate', 'ASC')->addOrderBy('d.id', 'ASC');
        if ($ownScope) {
            $finQb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
        }
        /** @var list<CommercialDocument> $finDocs */
        $finDocs = $finQb->getQuery()->getResult();

        $monthLabels = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $chartStart = $from->modify('first day of this month');
        $minChartStart = $to->modify('first day of -11 months');
        if ($chartStart < $minChartStart) {
            $chartStart = $minChartStart;
        }
        $months = [];
        $cursor = $chartStart;
        $guard = 0;
        while ($cursor <= $to && $guard < 24) {
            $months[$cursor->format('Y-m')] = [
                'label' => $monthLabels[(int) $cursor->format('n') - 1].' '.$cursor->format('y'),
                'sales' => 0.0,
                'purchases' => 0.0,
                'margin' => 0.0,
            ];
            $cursor = $cursor->modify('+1 month');
            $guard++;
        }

        $caHt = 0.0;
        $caTtc = 0.0;
        $taxTotal = 0.0;
        $marginTotal = 0.0;
        $invoiceCount = 0;
        $creditCount = 0;
        $clients = [];
        $products = [];

        /** @var CommercialDocument $doc */
        foreach ($finDocs as $doc) {
            // Les factures d'acompte ne sont pas comptées : le chiffre d'affaires est reconnu à la facture finale (montant intégral).
            if ($doc->invoiceKind === 'deposit') {
                continue;
            }
            $sign = $doc->type === 'invoice' ? 1 : -1;
            $rate = $doc->getRate();
            $docTtc = (float) $doc->total * $sign * $rate;
            $docHt = (float) $doc->subtotal * $sign * $rate;
            $docTax = (float) $doc->taxTotal * $sign * $rate;
            $docMargin = 0.0;
            foreach ($doc->lines as $line) {
                $lineMargin = ((float) $line->unitPrice * (1 - (float) $line->discountPercent / 100) * $rate - (float) ($line->product?->purchaseCost ?? 0)) * (float) $line->quantity;
                $docMargin += $lineMargin;
                $productKey = $line->product?->id ? 'p'.$line->product->id : 'd'.mb_strtolower($line->designation);
                if (!isset($products[$productKey])) {
                    $products[$productKey] = [
                        'name' => $line->product?->name ?? $line->designation,
                        'sku' => $line->product?->sku ?? '—',
                        'unit' => $line->unit,
                        'category' => $line->product?->category ?? '—',
                        'quantity' => 0.0,
                        'net_ht' => 0.0,
                        'margin' => 0.0,
                    ];
                }
                $products[$productKey]['quantity'] += (float) $line->quantity * $sign;
                $products[$productKey]['net_ht'] += (float) $line->totalHt * $sign * $rate;
                $products[$productKey]['margin'] += $lineMargin * $sign;
            }
            $caHt += $docHt;
            $caTtc += $docTtc;
            $taxTotal += $docTax;
            $marginTotal += $docMargin * $sign;
            if ($doc->type === 'invoice') {
                $invoiceCount++;
            } else {
                $creditCount++;
            }

            $tpKey = $doc->thirdParty?->id ?? 0;
            if (!isset($clients[$tpKey])) {
                $clients[$tpKey] = [
                    'thirdParty' => $doc->thirdParty,
                    'name' => $doc->thirdParty?->name ?? '—',
                    'code' => $doc->thirdParty?->code ?? '',
                    'revenue' => 0.0,
                    'invoices' => 0,
                    'credits' => 0,
                ];
            }
            $clients[$tpKey]['revenue'] += $docTtc;
            if ($doc->type === 'invoice') {
                $clients[$tpKey]['invoices']++;
            } else {
                $clients[$tpKey]['credits']++;
            }

            $key = $doc->issueDate->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['sales'] += $docTtc;
                $months[$key]['margin'] += $docMargin * $sign;
            }
        }

        // --- Achats ---
        $purchaseRows = [];
        $purchasesTotal = 0.0;
        $purchaseCount = 0;
        if ($canPurchase) {
            $poQb = $this->em->createQueryBuilder()->select('d', 't', 'o')
                ->from(CommercialDocument::class, 'd')->join('d.thirdParty', 't')->leftJoin('d.owner', 'o')
                ->andWhere('d.company = :company')->andWhere('d.type = :type')
                ->andWhere('d.status IN (:statuses)')
                ->andWhere('d.issueDate >= :from')->andWhere('d.issueDate <= :to')
                ->setParameter('company', $company)->setParameter('type', 'purchase_order')
                ->setParameter('statuses', ['confirmed', 'partially_received', 'received'])
                ->setParameter('from', $from)->setParameter('to', $to)
                ->orderBy('d.issueDate', 'DESC');
            if ($ownScope) {
                $poQb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
            }
            /** @var list<CommercialDocument> $purchaseRows */
            $purchaseRows = $poQb->getQuery()->getResult();
            foreach ($purchaseRows as $po) {
                $purchasesTotal += (float) $po->totalBase;
                $purchaseCount++;
                $key = $po->issueDate->format('Y-m');
                if (isset($months[$key])) {
                    $months[$key]['purchases'] += (float) $po->totalBase;
                }
            }
        }

        // --- Performance commerciale (devis / commandes) ---
        $owners = [];
        $ensureOwner = function (?User $owner) use (&$owners): string {
            $key = $owner?->id ? 'u'.$owner->id : 'none';
            if (!isset($owners[$key])) {
                $owners[$key] = [
                    'name' => $owner?->name ?? 'Non assigné',
                    'role' => $owner?->getRoleLabel() ?? '—',
                    'color' => $owner?->color ?? '#64748b',
                    'quotes' => 0,
                    'quotes_won' => 0,
                    'orders' => 0,
                    'revenue' => 0.0,
                ];
            }

            return $key;
        };

        $quoteQb = $this->em->createQueryBuilder()->select('d', 'o')->from(CommercialDocument::class, 'd')->leftJoin('d.owner', 'o')
            ->andWhere('d.company = :company')->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->andWhere('d.issueDate >= :from')->andWhere('d.issueDate <= :to')
            ->setParameter('company', $company)->setParameter('type', 'quote')
            ->setParameter('statuses', ['sent', 'accepted', 'converted', 'refused'])
            ->setParameter('from', $from)->setParameter('to', $to);
        if ($ownScope) {
            $quoteQb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
        }
        foreach ($quoteQb->getQuery()->getResult() as $quote) {
            $key = $ensureOwner($quote->owner);
            $owners[$key]['quotes']++;
            if (in_array($quote->status, ['accepted', 'converted'], true)) {
                $owners[$key]['quotes_won']++;
            }
        }
        $orderQb = $this->em->createQueryBuilder()->select('d', 'o')->from(CommercialDocument::class, 'd')->leftJoin('d.owner', 'o')
            ->andWhere('d.company = :company')->andWhere('d.type = :type')
            ->andWhere('d.status IN (:statuses)')
            ->andWhere('d.issueDate >= :from')->andWhere('d.issueDate <= :to')
            ->setParameter('company', $company)->setParameter('type', 'order')
            ->setParameter('statuses', ['confirmed', 'partially_delivered', 'delivered'])
            ->setParameter('from', $from)->setParameter('to', $to);
        if ($ownScope) {
            $orderQb->andWhere('d.owner = :owner')->setParameter('owner', $ownScope);
        }
        foreach ($orderQb->getQuery()->getResult() as $order) {
            $key = $ensureOwner($order->owner);
            $owners[$key]['orders']++;
        }
        foreach ($finDocs as $doc) {
            if ($doc->invoiceKind === 'deposit') {
                continue;
            }
            $key = $ensureOwner($doc->owner);
            $owners[$key]['revenue'] += ((float) $doc->totalBase) * ($doc->type === 'invoice' ? 1 : -1);
        }
        foreach ($owners as &$ownerRow) {
            $ownerRow['conversion'] = $ownerRow['quotes'] > 0 ? round($ownerRow['quotes_won'] / $ownerRow['quotes'] * 100, 1) : 0.0;
            $ownerRow['revenue'] = AmountService::roundForCompany($company, $ownerRow['revenue']);
        }
        unset($ownerRow);
        usort($owners, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        // --- Classements ---
        $clientRows = array_values($clients);
        foreach ($clientRows as &$clientRow) {
            $clientRow['outstanding'] = ($canFinance && $clientRow['thirdParty'] instanceof ThirdParty)
                ? $this->invoices->getCustomerOutstanding($clientRow['thirdParty'])
                : null;
            $clientRow['revenue'] = AmountService::roundForCompany($company, $clientRow['revenue']);
        }
        unset($clientRow);
        usort($clientRows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        $topClients = array_slice($clientRows, 0, 10);

        $productRows = array_values($products);
        foreach ($productRows as &$productRow) {
            $productRow['quantity'] = round($productRow['quantity'], 3);
            $productRow['net_ht'] = AmountService::roundForCompany($company, $productRow['net_ht']);
            $productRow['margin'] = AmountService::roundForCompany($company, $productRow['margin']);
            $productRow['margin_rate'] = $productRow['net_ht'] > 0 ? round($productRow['margin'] / $productRow['net_ht'] * 100, 1) : 0.0;
        }
        unset($productRow);
        usort($productRows, fn ($a, $b) => $b['net_ht'] <=> $a['net_ht']);
        $topProducts = array_slice($productRows, 0, 10);

        // --- Encours / balance âgée ---
        $aging = null;
        $paymentsTotal = 0.0;
        $paymentsCount = 0;
        if ($canFinance) {
            $aging = $this->invoices->getAging($company, $ownScope);
            $payQb = $this->em->createQueryBuilder()->select('COUNT(p.id)', 'COALESCE(SUM(p.amount), 0)')
                ->from(\App\Entity\Payment::class, 'p')->join('p.thirdParty', 't')
                ->andWhere('p.company = :company')->andWhere('p.date >= :from')->andWhere('p.date <= :to')
                ->setParameter('company', $company)->setParameter('from', $from)->setParameter('to', $to);
            if ($ownScope) {
                $payQb->andWhere('t.owner = :owner')->setParameter('owner', $ownScope);
            }
            $payRow = $payQb->getQuery()->getSingleResult();
            $paymentsCount = (int) $payRow[1];
            $paymentsTotal = AmountService::roundForCompany($company, (float) $payRow[2]);
        }

        // --- Stocks ---
        $stock = null;
        if ($canStock) {
            $stockValue = 0.0;
            $stockSaleValue = 0.0;
            $lowStock = [];
            $stockProducts = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
            foreach ($stockProducts as $product) {
                $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
                $physical = 0.0;
                $available = 0.0;
                foreach ($levels as $level) {
                    $physical += $level->getQuantityFloat();
                    $available += $level->getAvailable();
                }
                $stockValue += $physical * (float) $product->purchaseCost;
                $stockSaleValue += $physical * (float) $product->salePrice;
                if ($available <= (float) $product->minStock) {
                    $lowStock[] = [
                        'product' => $product,
                        'available' => round($available, 3),
                        'min' => (float) $product->minStock,
                        'ratio' => (float) $product->minStock > 0 ? $available / (float) $product->minStock : ($available <= 0 ? 0 : 999),
                    ];
                }
            }
            usort($lowStock, fn ($a, $b) => $a['ratio'] <=> $b['ratio']);
            $stock = [
                'value' => AmountService::roundForCompany($company, $stockValue),
                'sale_value' => AmountService::roundForCompany($company, $stockSaleValue),
                'potential_margin' => AmountService::roundForCompany($company, $stockSaleValue - $stockValue),
                'low_count' => count($lowStock),
                'low_stock' => array_slice($lowStock, 0, 8),
            ];
        }

        $monthsList = array_values($months);
        $chart = [
            'labels' => array_column($monthsList, 'label'),
            'sales' => array_map(fn ($m) => AmountService::roundForCompany($company, $m['sales']), $monthsList),
            'purchases' => array_map(fn ($m) => AmountService::roundForCompany($company, $m['purchases']), $monthsList),
            'margin' => array_map(fn ($m) => AmountService::roundForCompany($company, $m['margin']), $monthsList),
        ];
        $salesBase = 0.0;
        foreach ($monthsList as $m) {
            $salesBase += (float) $m['sales'];
        }

        return [
            'today' => $today,
            'canPurchase' => $canPurchase,
            'canFinance' => $canFinance,
            'canStock' => $canStock,
            'kpis' => [
                'ca_ht' => AmountService::roundForCompany($company, $caHt),
                'ca_ttc' => AmountService::roundForCompany($company, $caTtc),
                'tax' => AmountService::roundForCompany($company, $taxTotal),
                'margin' => AmountService::roundForCompany($company, $marginTotal),
                'margin_rate' => $caHt > 0 ? round($marginTotal / $caHt * 100, 1) : 0.0,
                'invoice_count' => $invoiceCount,
                'credit_count' => $creditCount,
                'average_invoice' => $invoiceCount > 0 ? AmountService::roundForCompany($company, $caTtc / $invoiceCount) : 0.0,
                'purchases' => AmountService::roundForCompany($company, $purchasesTotal),
                'purchase_count' => $purchaseCount,
                'payments' => $paymentsTotal,
                'payments_count' => $paymentsCount,
                'outstanding' => $aging ? $aging['total'] : null,
            ],
            'months' => $monthsList,
            'chart' => $chart,
            'salesBase' => $salesBase,
            'topClients' => $topClients,
            'topProducts' => $topProducts,
            'commercials' => $owners,
            'purchases' => array_slice($purchaseRows, 0, 8),
            'aging' => $aging,
            'stock' => $stock,
            'finDocs' => $finDocs,
            'clientRows' => $clientRows,
            'productRows' => $productRows,
        ];
    }

    private function export(string $type, User $user, \App\Entity\Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): Response
    {
        $data = $this->buildReport($user, $company, $from, $to);
        $lines = [];
        $decimals = AmountService::decimalsFor($company);
        $money = fn ($v) => number_format(AmountService::roundForCompany($company, (float) $v), $decimals, ',', '');
        $qtyFmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ''), '0'), ',');

        switch ($type) {
            case 'clients':
                $lines[] = ['Client', 'Code', 'Factures', 'Avoirs', 'CA TTC', 'Encours'];
                foreach ($data['clientRows'] as $row) {
                    $lines[] = [$row['name'], $row['code'], $row['invoices'], $row['credits'], $money($row['revenue']), $row['outstanding'] !== null ? $money($row['outstanding']) : ''];
                }
                break;
            case 'produits':
                $lines[] = ['Article', 'SKU', 'Unité', 'Catégorie', 'Quantité vendue', 'CA HT', 'Marge HT', 'Taux de marge %'];
                foreach ($data['productRows'] as $row) {
                    $lines[] = [$row['name'], $row['sku'], $row['unit'], $row['category'], $qtyFmt($row['quantity']), $money($row['net_ht']), $money($row['margin']), number_format($row['margin_rate'], 1, ',', '')];
                }
                break;
            case 'commercial':
                $lines[] = ['Commercial', 'Rôle', 'Devis émis', 'Devis gagnés', 'Taux de conversion %', 'Commandes', 'CA TTC'];
                foreach ($data['commercials'] as $row) {
                    $lines[] = [$row['name'], $row['role'], $row['quotes'], $row['quotes_won'], number_format($row['conversion'], 1, ',', ''), $row['orders'], $money($row['revenue'])];
                }
                break;
            case 'balance':
                $lines[] = ['Facture', 'Client', 'Date', 'Échéance', 'Jours de retard', 'Total TTC', 'Solde dû', 'Tranche'];
                if ($data['aging']) {
                    foreach ($data['aging']['invoices'] as $row) {
                        /** @var CommercialDocument $inv */
                        $inv = $row['invoice'];
                        $days = $row['daysOverdue'];
                        $tranche = $days <= 0 ? 'Non échue' : ($days <= 30 ? '1-30 j' : ($days <= 60 ? '31-60 j' : ($days <= 90 ? '61-90 j' : '> 90 j')));
                        $lines[] = [$inv->number, $inv->thirdParty?->name ?? '', $inv->issueDate->format('d/m/Y'), $inv->dueDate?->format('d/m/Y') ?? '', $days, $money($inv->total), $money($row['balance']), $tranche];
                    }
                }
                break;
            case 'stock':
                $lines[] = ['Article', 'SKU', 'Dépôt', 'Physique', 'Réservé', 'Disponible', 'Seuil min.', 'Coût unitaire', 'Valeur achat'];
                $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
                $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
                foreach ($products as $product) {
                    foreach ($warehouses as $warehouse) {
                        $level = $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $product, 'warehouse' => $warehouse]);
                        $physical = $level ? $level->getQuantityFloat() : 0.0;
                        $reserved = $level ? $level->getReservedFloat() : 0.0;
                        $lines[] = [$product->name, $product->sku, $warehouse->name, $qtyFmt($physical), $qtyFmt($reserved), $qtyFmt($physical - $reserved), $qtyFmt($product->minStock), $money($product->purchaseCost), $money($physical * (float) $product->purchaseCost)];
                    }
                }
                break;
            case 'ventes':
            default:
                $lines[] = ['Rapport de ventes', $from->format('d/m/Y').' au '.$to->format('d/m/Y')];
                $lines[] = [];
                $lines[] = ['Indicateur', 'Valeur'];
                $lines[] = ['Chiffre d’affaires HT', $money($data['kpis']['ca_ht'])];
                $lines[] = ['Chiffre d’affaires TTC', $money($data['kpis']['ca_ttc'])];
                $lines[] = ['TVA collectée', $money($data['kpis']['tax'])];
                $lines[] = ['Marge brute HT', $money($data['kpis']['margin'])];
                $lines[] = ['Taux de marge %', number_format($data['kpis']['margin_rate'], 1, ',', '')];
                $lines[] = ['Nombre de factures', $data['kpis']['invoice_count']];
                $lines[] = ['Nombre d’avoirs', $data['kpis']['credit_count']];
                $lines[] = ['Panier moyen TTC', $money($data['kpis']['average_invoice'])];
                $lines[] = ['Achats (commandes fournisseurs)', $money($data['kpis']['purchases'])];
                $lines[] = ['Encaissements', $money($data['kpis']['payments'])];
                $lines[] = [];
                $lines[] = ['Mois', 'Ventes TTC', 'Achats', 'Marge HT'];
                foreach ($data['months'] as $m) {
                    $lines[] = [$m['label'], $money($m['sales']), $money($m['purchases']), $money($m['margin'])];
                }
                $lines[] = [];
                $lines[] = ['Type', 'Numéro', 'Date', 'Client', 'Statut', 'Total HT', 'TVA', 'Total TTC', 'Propriétaire'];
                foreach ($data['finDocs'] as $doc) {
                    $lines[] = [$doc->getTypeLabel(), $doc->number, $doc->issueDate->format('d/m/Y'), $doc->thirdParty?->name ?? '', $doc->getStatusLabel(), $money($doc->subtotal), $money($doc->taxTotal), $money($doc->total), $doc->owner?->name ?? ''];
                }
                break;
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($lines as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        $this->audit->log('export', 'report', null, sprintf('Export CSV du rapport « %s » (%s → %s)', $type, $from->format('d/m/Y'), $to->format('d/m/Y')), [
            'type' => $type,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
        ]);

        $filename = sprintf('one-fact-rapport-%s-%s-%s.csv', $type, $from->format('Ymd'), $to->format('Ymd'));

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value ? $d : null;
    }
}
