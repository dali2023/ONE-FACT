<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class StockController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly StockService $stock,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/stocks', name: 'app_stock_levels', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();

        $q = trim((string) $request->query->get('q', ''));
        $warehouseId = $this->inputInt($request, 'warehouse', 0);
        $onlyLow = $request->query->getBoolean('low');
        $category = trim((string) $request->query->get('category', ''));
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 12;

        /** @var list<Warehouse> $warehouses */
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
        $selectedWarehouse = null;
        foreach ($warehouses as $w) {
            if ($w->id === $warehouseId) {
                $selectedWarehouse = $w;
            }
        }
        $columns = $selectedWarehouse ? [$selectedWarehouse] : $warehouses;

        $products = $this->em->createQueryBuilder()->select('p')->from(Product::class, 'p')
            ->andWhere('p.company = :company')->andWhere('p.type = :type')->andWhere('p.active = true')
            ->setParameter('company', $company)->setParameter('type', 'stockable')
            ->orderBy('p.name', 'ASC')->getQuery()->getResult();

        $categories = [];
        $allRows = [];
        $kpis = ['value' => 0.0, 'sale_value' => 0.0, 'low' => 0, 'references' => 0, 'units' => 0.0, 'reserved' => 0.0];
        /** @var Product $product */
        foreach ($products as $product) {
            if ($product->category) {
                $categories[$product->category] = true;
            }
            $levelsMap = [];
            $totalPhysical = 0.0;
            $totalReserved = 0.0;
            $totalAvailable = 0.0;
            foreach ($warehouses as $w) {
                $level = $this->stock->getLevel($product, $w);
                $physical = $level ? $level->getQuantityFloat() : 0.0;
                $reserved = $level ? $level->getReservedFloat() : 0.0;
                $levelsMap[$w->id] = ['physical' => $physical, 'reserved' => $reserved, 'available' => round($physical - $reserved, 3)];
                if (!$selectedWarehouse || $selectedWarehouse->id === $w->id) {
                    $totalPhysical += $physical;
                    $totalReserved += $reserved;
                    $totalAvailable += $physical - $reserved;
                }
            }
            $kpis['references']++;
            $kpis['units'] += $totalPhysical;
            $kpis['value'] += $totalPhysical * (float) $product->purchaseCost;
            $kpis['sale_value'] += $totalPhysical * (float) $product->salePrice;
            $kpis['reserved'] += $totalReserved;
            $low = round($totalAvailable, 3) <= (float) $product->minStock;
            if ($low) {
                $kpis['low']++;
            }

            // KPIs globaux (tous dépôts) pour les indicateurs
            if ($q !== '' || $onlyLow || $category !== '') {
                // les KPIs restent calculés sur l'ensemble du catalogue
            }
            if ($q !== '') {
                $needle = mb_strtolower(str_replace(['%', '_'], '', $q));
                $haystack = mb_strtolower($product->name.' '.$product->sku.' '.($product->category ?? '').' '.($product->barcode ?? ''));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }
            if ($category !== '' && $product->category !== $category) {
                continue;
            }
            if ($onlyLow && !$low) {
                continue;
            }
            $allRows[] = [
                'product' => $product,
                'levels' => $levelsMap,
                'physical' => round($totalPhysical, 3),
                'reserved' => round($totalReserved, 3),
                'available' => round($totalAvailable, 3),
                'low' => $low,
                'value' => AmountService::roundForCompany($company, $totalPhysical * (float) $product->purchaseCost),
            ];
        }
        $kpis['value'] = AmountService::roundForCompany($company, $kpis['value']);
        $kpis['sale_value'] = AmountService::roundForCompany($company, $kpis['sale_value']);
        $kpis['reserved'] = round($kpis['reserved'], 3);
        $sortedCategories = array_keys($categories);
        sort($sortedCategories);

        $total = count($allRows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = array_slice($allRows, ($page - 1) * $perPage, $perPage);

        return $this->renderPage('stock/index.html.twig', [
            'rows' => $rows,
            'warehouses' => $warehouses,
            'columns' => $columns,
            'selectedWarehouse' => $selectedWarehouse,
            'warehouseId' => $selectedWarehouse?->id ?? 0,
            'q' => $q,
            'category' => $category,
            'categories' => $sortedCategories,
            'onlyLow' => $onlyLow,
            'kpis' => $kpis,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ], 'stock_levels');
    }

    #[Route('/stocks/mouvements', name: 'app_stock_movements', methods: ['GET'])]
    public function movements(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $type = (string) $request->query->get('type', '');
        $warehouseId = $this->inputInt($request, 'warehouse', 0);
        $dateFrom = trim((string) $request->query->get('date_from', ''));
        $dateTo = trim((string) $request->query->get('date_to', ''));
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 15;

        $base = $this->em->createQueryBuilder()->from(StockMovement::class, 'm')
            ->join('m.product', 'p')->join('m.warehouse', 'w')
            ->andWhere('m.company = :company')->setParameter('company', $company);
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $base->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(m.reference, \'\')) LIKE :q OR LOWER(COALESCE(m.reason, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($type !== '' && isset(StockMovement::TYPE_LABELS[$type])) {
            $base->andWhere('m.type = :type')->setParameter('type', $type);
        }
        if ($warehouseId > 0) {
            $base->andWhere('m.warehouse = :w')->setParameter('w', $warehouseId);
        }
        if ($dateFrom !== '' && $this->isValidDate($dateFrom)) {
            $base->andWhere('m.createdAt >= :from')->setParameter('from', new \DateTimeImmutable($dateFrom.' 00:00:00'));
        }
        if ($dateTo !== '' && $this->isValidDate($dateTo)) {
            $base->andWhere('m.createdAt <= :to')->setParameter('to', new \DateTimeImmutable($dateTo.' 23:59:59'));
        }

        $summary = (clone $base)->select("COUNT(m.id)", "COALESCE(SUM(CASE WHEN m.quantity > 0 THEN m.quantity ELSE 0 END), 0)", "COALESCE(SUM(CASE WHEN m.quantity < 0 THEN -m.quantity ELSE 0 END), 0)")
            ->getQuery()->getSingleResult();
        $total = (int) $summary[1];
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        /** @var list<StockMovement> $movements */
        $movements = $base->select('m', 'p', 'w', 'u')->leftJoin('m.createdBy', 'u')
            ->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        $typeTotals = [];
        foreach ((clone $base)->select('m.type', 'COUNT(m.id)')->groupBy('m.type')->getQuery()->getResult() as $row) {
            $typeTotals[$row['type']] = (int) $row[1];
        }

        return $this->renderPage('stock/movements.html.twig', [
            'movements' => $movements,
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']),
            'types' => StockMovement::TYPE_LABELS,
            'typeTotals' => $typeTotals,
            'q' => $q,
            'type' => $type,
            'warehouseId' => $warehouseId,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'kpis' => [
                'in' => round((float) $summary[2], 3),
                'out' => round((float) $summary[3], 3),
                'count' => $total,
            ],
        ], 'stock_movements');
    }

    #[Route('/stocks/transfert', name: 'app_stock_transfer', methods: ['GET', 'POST'])]
    public function transfer(Request $request): Response
    {
        $this->denyPerm('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
        $form = [
            'product_id' => $this->inputInt($request, 'product_id') ?: ($products[0]->id ?? null),
            'from_id' => $this->inputInt($request, 'from_id') ?: ($warehouses[0]->id ?? null),
            'to_id' => $this->inputInt($request, 'to_id') ?: ($warehouses[1]->id ?? $warehouses[0]->id ?? null),
            'quantity' => '',
            'reason' => '',
        ];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = [
                'product_id' => $this->inputInt($request, 'product_id', 0, true) ?: null,
                'from_id' => $this->inputInt($request, 'from_id', 0, true) ?: null,
                'to_id' => $this->inputInt($request, 'to_id', 0, true) ?: null,
                'quantity' => trim((string) $request->request->get('quantity', '')),
                'reason' => trim((string) $request->request->get('reason', '')),
            ];
            $product = $form['product_id'] ? $this->em->getRepository(Product::class)->find($form['product_id']) : null;
            $from = $form['from_id'] ? $this->em->getRepository(Warehouse::class)->find($form['from_id']) : null;
            $to = $form['to_id'] ? $this->em->getRepository(Warehouse::class)->find($form['to_id']) : null;
            if (!$product || $product->company?->id !== $company->id || $product->type !== 'stockable') {
                $errors['product_id'] = 'Article stockable invalide.';
            }
            if (!$from || $from->company?->id !== $company->id) {
                $errors['from_id'] = 'Dépôt source invalide.';
            }
            if (!$to || $to->company?->id !== $company->id) {
                $errors['to_id'] = 'Dépôt de destination invalide.';
            }
            if ($from && $to && $from->id === $to->id) {
                $errors['to_id'] = 'Le dépôt de destination doit être différent du dépôt source.';
            }
            $quantity = (float) str_replace(',', '.', $form['quantity']);
            if (!is_numeric(str_replace(',', '.', $form['quantity'])) || $quantity <= 0) {
                $errors['quantity'] = 'La quantité doit être supérieure à zéro.';
            }
            if (!$errors) {
                try {
                    /** @var Product $product */
                    /** @var Warehouse $from */
                    /** @var Warehouse $to */
                    $reference = $this->stock->transfer($product, $from, $to, $quantity, $form['reason'] !== '' ? $form['reason'] : null, $user);
                    $this->addFlash('success', sprintf('Transfert %s enregistré : %s × %s de %s vers %s.', $reference, $this->fmtQty($quantity), $product->name, $from->name, $to->name));

                    return $this->redirectToRoute('app_stock_movements', ['q' => $reference]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }

        $levels = [];
        $selectedProduct = null;
        if ($form['product_id']) {
            $candidate = $this->em->getRepository(Product::class)->find($form['product_id']);
            if ($candidate && $candidate->company?->id === $company->id) {
                $selectedProduct = $candidate;
            }
        }
        if ($selectedProduct) {
            foreach ($warehouses as $w) {
                $level = $this->stock->getLevel($selectedProduct, $w);
                $levels[$w->id] = $level ? ['physical' => $level->getQuantityFloat(), 'reserved' => $level->getReservedFloat(), 'available' => $level->getAvailable()] : ['physical' => 0.0, 'reserved' => 0.0, 'available' => 0.0];
            }
        }

        return $this->renderPage('stock/transfer.html.twig', [
            'warehouses' => $warehouses,
            'products' => $products,
            'form' => $form,
            'errors' => $errors,
            'levels' => $levels,
            'selectedProduct' => $selectedProduct,
        ], 'stock_levels');
    }

    #[Route('/stocks/ajustement', name: 'app_stock_adjust', methods: ['GET', 'POST'])]
    public function adjust(Request $request): Response
    {
        $this->denyPerm('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
        $form = [
            'product_id' => $this->inputInt($request, 'product_id') ?: ($products[0]->id ?? null),
            'warehouse_id' => $this->inputInt($request, 'warehouse_id') ?: ($warehouses[0]->id ?? null),
            'counted_quantity' => '',
            'reason' => '',
        ];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = [
                'product_id' => $this->inputInt($request, 'product_id', 0, true) ?: null,
                'warehouse_id' => $this->inputInt($request, 'warehouse_id', 0, true) ?: null,
                'counted_quantity' => trim((string) $request->request->get('counted_quantity', '')),
                'reason' => trim((string) $request->request->get('reason', '')),
            ];
            $product = $form['product_id'] ? $this->em->getRepository(Product::class)->find($form['product_id']) : null;
            $warehouse = $form['warehouse_id'] ? $this->em->getRepository(Warehouse::class)->find($form['warehouse_id']) : null;
            if (!$product || $product->company?->id !== $company->id || $product->type !== 'stockable') {
                $errors['product_id'] = 'Article stockable invalide.';
            }
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                $errors['warehouse_id'] = 'Dépôt invalide.';
            }
            $counted = (float) str_replace(',', '.', $form['counted_quantity']);
            if (!is_numeric(str_replace(',', '.', $form['counted_quantity'])) || $counted < 0) {
                $errors['counted_quantity'] = 'La quantité comptée doit être un nombre positif ou nul.';
            }
            if ($form['reason'] === '') {
                $errors['reason'] = 'Indiquez le motif de l’ajustement.';
            }
            if (!$errors) {
                try {
                    /** @var Product $product */
                    /** @var Warehouse $warehouse */
                    $before = $this->stock->getPhysical($product, $warehouse);
                    $movement = $this->stock->adjustInventory($product, $warehouse, $counted, $form['reason'], $user);
                    if ($movement === null) {
                        $this->addFlash('info', sprintf('Aucun écart pour « %s » dans %s : le stock physique correspond déjà à la quantité comptée (%s).', $product->name, $warehouse->name, $this->fmtQty($counted)));
                    } else {
                        $diff = $counted - $before;
                        $this->addFlash('success', sprintf('Ajustement enregistré pour « %s » dans %s : %s → %s (%s%s).', $product->name, $warehouse->name, $this->fmtQty($before), $this->fmtQty($counted), $diff > 0 ? '+' : '', $this->fmtQty($diff)));
                    }

                    return $this->redirectToRoute('app_stock_levels', ['warehouse' => $warehouse->id, 'q' => $product->sku]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }

        $current = null;
        $selectedProduct = null;
        $selectedWarehouse = null;
        if ($form['product_id']) {
            $selectedProduct = $this->em->getRepository(Product::class)->find($form['product_id']);
        }
        if ($form['warehouse_id']) {
            $selectedWarehouse = $this->em->getRepository(Warehouse::class)->find($form['warehouse_id']);
        }
        if ($selectedProduct && $selectedWarehouse && $selectedProduct->company?->id === $company->id && $selectedWarehouse->company?->id === $company->id) {
            $current = [
                'physical' => $this->stock->getPhysical($selectedProduct, $selectedWarehouse),
                'reserved' => $this->stock->getReserved($selectedProduct, $selectedWarehouse),
                'available' => $this->stock->getAvailable($selectedProduct, $selectedWarehouse),
            ];
        }

        return $this->renderPage('stock/adjust.html.twig', [
            'warehouses' => $warehouses,
            'products' => $products,
            'form' => $form,
            'errors' => $errors,
            'current' => $current,
            'selectedProduct' => $selectedProduct,
            'selectedWarehouse' => $selectedWarehouse,
        ], 'stock_levels');
    }

    #[Route('/stocks/lots', name: 'app_stock_lots', methods: ['GET'])]
    public function lots(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $filter = (string) $request->query->get('etat', 'all');
        $warehouseId = $this->inputInt($request, 'warehouse', 0);
        $qb = $this->em->createQueryBuilder()->select('l', 'p', 'v', 'w')->from(StockLot::class, 'l')
            ->join('l.product', 'p')->leftJoin('l.variant', 'v')->join('l.warehouse', 'w')
            ->andWhere('l.company = :company')->setParameter('company', $company)
            ->orderBy('CASE WHEN l.expiryDate IS NULL THEN 1 ELSE 0 END', 'ASC')
            ->addOrderBy('l.expiryDate', 'ASC')->addOrderBy('l.id', 'ASC');
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(l.lotNumber) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q')->setParameter('q', $term);
        }
        if ($warehouseId > 0) {
            $qb->andWhere('l.warehouse = :w')->setParameter('w', $warehouseId);
        }
        $today = new \DateTimeImmutable('today');
        $alertDays = max(0, $company->expiryAlertDays);
        $rows = [];
        $counts = ['all' => 0, 'expired' => 0, 'soon' => 0, 'ok' => 0, 'empty' => 0];
        foreach ($qb->getQuery()->getResult() as $lot) {
            /** @var StockLot $lot */
            $state = 'ok';
            if ($lot->getQuantityFloat() <= 0.0005) {
                $state = 'empty';
            } elseif ($lot->expiryDate) {
                if ($lot->expiryDate < $today) {
                    $state = 'expired';
                } elseif ($lot->expiryDate <= $today->modify('+'.$alertDays.' days')) {
                    $state = 'soon';
                }
            }
            $counts['all']++;
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            if ($filter !== 'all' && $filter !== $state) {
                continue;
            }
            $rows[] = ['lot' => $lot, 'state' => $state];
        }
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
        $totalValue = 0.0;
        foreach ($rows as $row) {
            if ($row['lot']->getQuantityFloat() > 0) {
                $totalValue += $row['lot']->getQuantityFloat() * (float) $row['lot']->unitCost;
            }
        }

        return $this->renderPage('stock/lots.html.twig', [
            'rows' => $rows,
            'counts' => $counts,
            'filter' => $filter,
            'q' => $q,
            'warehouseId' => $warehouseId,
            'warehouses' => $warehouses,
            'today' => $today,
            'expiryAlertDays' => $alertDays,
            'totalValue' => AmountService::roundForCompany($company, $totalValue),
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
        ], 'stock_lots');
    }

    #[Route('/stocks/reception', name: 'app_stock_receive', methods: ['GET', 'POST'])]
    public function receive(Request $request): Response
    {
        $this->denyPerm('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
        $variants = $this->em->getRepository(ProductVariant::class)->findBy(['company' => $company, 'active' => true], ['sku' => 'ASC']);
        $form = [
            'product_id' => $this->inputInt($request, 'product_id') ?: ($products[0]->id ?? null),
            'variant_id' => $this->inputInt($request, 'variant_id') ?: null,
            'warehouse_id' => $this->inputInt($request, 'warehouse_id') ?: ($warehouses[0]->id ?? null),
            'quantity' => '',
            'unit_cost' => '',
            'lot_number' => '',
            'expiry_date' => '',
            'reference' => '',
            'reason' => '',
        ];
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = [
                'product_id' => $this->inputInt($request, 'product_id', 0, true) ?: null,
                'variant_id' => $this->inputInt($request, 'variant_id', 0, true) ?: null,
                'warehouse_id' => $this->inputInt($request, 'warehouse_id', 0, true) ?: null,
                'quantity' => trim((string) $request->request->get('quantity', '')),
                'unit_cost' => trim((string) $request->request->get('unit_cost', '')),
                'lot_number' => trim((string) $request->request->get('lot_number', '')),
                'expiry_date' => trim((string) $request->request->get('expiry_date', '')),
                'reference' => trim((string) $request->request->get('reference', '')),
                'reason' => trim((string) $request->request->get('reason', '')),
            ];
            $product = $form['product_id'] ? $this->em->getRepository(Product::class)->find($form['product_id']) : null;
            $warehouse = $form['warehouse_id'] ? $this->em->getRepository(Warehouse::class)->find($form['warehouse_id']) : null;
            if (!$product || $product->company?->id !== $company->id || $product->type !== 'stockable') {
                $errors['product_id'] = 'Article stockable invalide.';
            }
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                $errors['warehouse_id'] = 'Dépôt invalide.';
            }
            $qty = (float) str_replace(',', '.', $form['quantity']);
            if (!is_numeric(str_replace(',', '.', $form['quantity'])) || $qty <= 0) {
                $errors['quantity'] = 'La quantité doit être supérieure à zéro.';
            }
            if ($form['unit_cost'] !== '' && (!is_numeric(str_replace(',', '.', $form['unit_cost'])) || (float) str_replace(',', '.', $form['unit_cost']) < 0)) {
                $errors['unit_cost'] = 'Coût unitaire invalide.';
            }
            if ($form['expiry_date'] !== '' && !$this->isValidDate($form['expiry_date'])) {
                $errors['expiry_date'] = 'Date de péremption invalide.';
            }
            if ($product && $product->usesLots() && $form['lot_number'] === '') {
                $errors['lot_number'] = 'Numéro de lot ou de série obligatoire pour cet article.';
            }
            if (!$errors) {
                try {
                    /** @var Product $product */
                    /** @var Warehouse $warehouse */
                    $movement = $this->stock->receive($company, $product, $warehouse, $user, $form);
                    $this->addFlash('success', sprintf('Entrée de stock enregistrée : %s × %s dans %s%s.', $this->fmtQty($qty), $product->name, $warehouse->name, $product->usesLots() ? ' — lot '.$form['lot_number'] : ''));

                    return $this->redirectToRoute('app_stock_lots', $product->usesLots() ? ['q' => $form['lot_number']] : ['q' => $product->sku]);
                } catch (\DomainException $e) {
                    $errors['_global'] = $e->getMessage();
                }
            }
        }
        $selectedProduct = null;
        if ($form['product_id']) {
            $candidate = $this->em->getRepository(Product::class)->find($form['product_id']);
            if ($candidate && $candidate->company?->id === $company->id) {
                $selectedProduct = $candidate;
            }
        }

        return $this->renderPage('stock/receive.html.twig', [
            'warehouses' => $warehouses,
            'products' => $products,
            'variants' => $variants,
            'form' => $form,
            'errors' => $errors,
            'selectedProduct' => $selectedProduct,
        ], 'stock_levels');
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value;
    }

    private function fmtQty(float $value): string
    {
        $formatted = number_format($value, 3, ',', "\u{202F}");

        return rtrim(rtrim($formatted, '0'), ',');
    }
}
