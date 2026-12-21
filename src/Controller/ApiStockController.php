<?php

namespace App\Controller;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1 — stock : lots et péremptions, réceptions, mouvements,
 * ajustements d’inventaire et transferts inter-dépôts.
 */
#[Route('/api/v1')]
class ApiStockController extends BaseController
{
    use ApiConcern;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly StockService $stock,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ------------------------------------------------------------------
    // Lots
    // ------------------------------------------------------------------

    #[Route('/stock/lots', name: 'api_stock_lots', methods: ['GET'])]
    public function lots(Request $request): JsonResponse
    {
        $this->requirePermission('stock.view');
        $company = $this->company();
        $qb = $this->em->createQueryBuilder()->select('l', 'p', 'v', 'w')->from(StockLot::class, 'l')
            ->join('l.product', 'p')->leftJoin('l.variant', 'v')->join('l.warehouse', 'w')
            ->andWhere('l.company = :company')->setParameter('company', $company)
            ->orderBy('CASE WHEN l.expiryDate IS NULL THEN 1 ELSE 0 END', 'ASC')
            ->addOrderBy('l.expiryDate', 'ASC')->addOrderBy('l.id', 'ASC');

        $productId = $request->query->getInt('product_id', 0);
        if ($productId > 0) {
            $qb->andWhere('l.product = :pid')->setParameter('pid', $productId);
        }
        $warehouseId = $request->query->getInt('warehouse_id', 0);
        if ($warehouseId > 0) {
            $qb->andWhere('l.warehouse = :wid')->setParameter('wid', $warehouseId);
        }
        $variantId = $request->query->getInt('variant_id', 0);
        if ($variantId > 0) {
            $qb->andWhere('l.variant = :vid')->setParameter('vid', $variantId);
        }
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(l.lotNumber) LIKE :q OR LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q')->setParameter('q', $term);
        }
        $state = trim((string) $request->query->get('state', ''));
        $today = new \DateTimeImmutable('today');
        $expiringDays = 30;

        $rows = [];
        foreach ($qb->getQuery()->getResult() as $lot) {
            $payload = $this->presenter->lot($lot);
            if ($state !== '' && $payload['status'] !== $state) {
                continue;
            }
            if ($request->query->has('expiring')) {
                $raw = strtolower(trim((string) $request->query->get('expiring')));
                $days = (int) ($raw === '' || $raw === '1' || $raw === 'true' ? $expiringDays : $raw);
                $expiringDays = max(0, $days);
                if ($payload['days_to_expiry'] === null || $payload['days_to_expiry'] < 0 || $payload['days_to_expiry'] > $expiringDays) {
                    continue;
                }
            }
            $rows[] = $payload;
        }

        [$page, $perPage] = $this->pageParams($request, 50);
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $data = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $summary = ['ok' => 0, 'expiring' => 0, 'expired' => 0, 'empty' => 0, 'value' => 0.0];
        foreach ($rows as $row) {
            $summary[$row['status']] = ($summary[$row['status']] ?? 0) + 1;
            $summary['value'] += (float) $row['value'];
        }
        $summary['value'] = \App\Service\AmountService::roundForCompany($company, $summary['value']);

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'pages' => $pages,
                'summary' => $summary,
            ],
        ]);
    }

    #[Route('/stock/lots/{id}', name: 'api_stock_lot_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function lotShow(int $id): JsonResponse
    {
        $this->requirePermission('stock.view');
        $company = $this->company();
        $lot = $this->em->getRepository(StockLot::class)->find($id);
        if (!$lot || $lot->company?->id !== $company->id) {
            throw new NotFoundHttpException('Lot introuvable.');
        }
        $payload = $this->presenter->lot($lot);
        $movements = $this->em->getRepository(StockMovement::class)->findBy(
            ['lot' => $lot],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
            100
        );
        $payload['movements'] = array_map(fn (StockMovement $m) => $this->presenter->movement($m), $movements);

        return new JsonResponse(['data' => $payload]);
    }

    // ------------------------------------------------------------------
    // Mouvements & réceptions
    // ------------------------------------------------------------------

    #[Route('/stock/movements', name: 'api_stock_movements', methods: ['GET'])]
    public function movements(Request $request): JsonResponse
    {
        $this->requirePermission('stock.view');
        $company = $this->company();
        [$page, $perPage] = $this->pageParams($request, 50);
        $qb = $this->em->createQueryBuilder()->from(StockMovement::class, 'm')
            ->andWhere('m.company = :company')->setParameter('company', $company);
        if ($request->query->getInt('product_id', 0) > 0) {
            $qb->andWhere('m.product = :pid')->setParameter('pid', $request->query->getInt('product_id'));
        }
        if ($request->query->getInt('warehouse_id', 0) > 0) {
            $qb->andWhere('m.warehouse = :wid')->setParameter('wid', $request->query->getInt('warehouse_id'));
        }
        if ($request->query->getInt('variant_id', 0) > 0) {
            $qb->andWhere('m.variant = :vid')->setParameter('vid', $request->query->getInt('variant_id'));
        }
        if ($request->query->getInt('lot_id', 0) > 0) {
            $qb->andWhere('m.lot = :lid')->setParameter('lid', $request->query->getInt('lot_id'));
        }
        $type = trim((string) $request->query->get('type', ''));
        if ($type !== '') {
            if (!isset(StockMovement::TYPE_LABELS[$type])) {
                throw new \DomainException('Type de mouvement invalide.');
            }
            $qb->andWhere('m.type = :type')->setParameter('type', $type);
        }
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->join('m.product', 'p')
                ->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(m.reference, \'\')) LIKE :q OR LOWER(COALESCE(m.reason, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $op) {
            $value = trim((string) $request->query->get($param, ''));
            if ($value !== '') {
                $this->assertDate($value, $param);
                $bound = $param === 'date_to' ? $value.' 23:59:59' : $value.' 00:00:00';
                $qb->andWhere('m.createdAt '.$op.' :'.$param)->setParameter($param, new \DateTimeImmutable($bound));
            }
        }
        $total = (int) (clone $qb)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = $qb->select('m', 'p', 'w', 'v', 'l')->join('m.product', 'p')->join('m.warehouse', 'w')
            ->leftJoin('m.variant', 'v')->leftJoin('m.lot', 'l')
            ->orderBy('m.createdAt', 'DESC')->addOrderBy('m.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return new JsonResponse([
            'data' => array_map(fn (StockMovement $m) => $this->presenter->movement($m), $rows),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages],
        ]);
    }

    #[Route('/stock/receive', name: 'api_stock_receive', methods: ['POST'])]
    public function receive(Request $request): JsonResponse
    {
        $this->requirePermission('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $product = $this->findProductForPayload($payload, $company);
        $warehouse = $this->findWarehouseForPayload($payload, $company);
        $quantity = $this->number($payload['quantity'] ?? null, 'La quantité');
        if ($quantity <= 0) {
            throw new \DomainException('La quantité réceptionnée doit être supérieure à zéro.');
        }
        $variantId = $this->optionalId($payload['variant_id'] ?? $payload['variantId'] ?? null);
        $unitCost = null;
        if (array_key_exists('unit_cost', $payload) && $payload['unit_cost'] !== null && $payload['unit_cost'] !== '') {
            $unitCost = (string) $this->number($payload['unit_cost'], 'Le coût unitaire');
            if ((float) $unitCost < 0) {
                throw new \DomainException('Le coût unitaire ne peut pas être négatif.');
            }
        }
        $expiryDate = $this->cleanString($payload['expiry_date'] ?? $payload['expiryDate'] ?? null);
        if ($expiryDate !== null) {
            $this->assertDate($expiryDate, 'La date de péremption');
        }
        $movement = $this->stock->receive($company, $product, $warehouse, $user, [
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'variant_id' => $variantId,
            'lot_number' => $this->cleanString($payload['lot_number'] ?? $payload['lotNumber'] ?? null),
            'expiry_date' => $expiryDate,
            'reference' => $this->cleanString($payload['reference'] ?? null),
            'reason' => $this->cleanString($payload['reason'] ?? null),
        ]);
        $lot = $movement->lot;
        $body = ['data' => [
            'movement' => $this->presenter->movement($movement),
            'lot' => $lot ? $this->presenter->lot($lot) : null,
        ]];
        $this->rememberIdempotent($request, $company, 201, $body);
        $headers = $lot ? ['Location' => '/api/v1/stock/lots/'.$lot->id] : [];

        return new JsonResponse($body, 201, $headers);
    }

    #[Route('/stock/adjust', name: 'api_stock_adjust', methods: ['POST'])]
    public function adjust(Request $request): JsonResponse
    {
        $this->requirePermission('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $product = $this->findProductForPayload($payload, $company);
        $warehouse = $this->findWarehouseForPayload($payload, $company);
        $counted = $this->number($payload['quantity'] ?? $payload['counted_quantity'] ?? null, 'La quantité comptée');
        if ($counted < 0) {
            throw new \DomainException('La quantité comptée ne peut pas être négative.');
        }
        $variant = null;
        $variantId = $this->optionalId($payload['variant_id'] ?? $payload['variantId'] ?? null);
        if ($variantId !== null) {
            $variant = $this->em->getRepository(ProductVariant::class)->find($variantId);
            if (!$variant || $variant->product?->id !== $product->id) {
                throw new \DomainException('Variante invalide pour cet article.');
            }
        }
        $reason = $this->cleanString($payload['reason'] ?? null) ?? '';
        $movement = $this->stock->adjustInventory($product, $warehouse, $counted, $reason, $user, $variant);
        $body = ['data' => [
            'movement' => $movement ? $this->presenter->movement($movement) : null,
            'adjusted' => $movement !== null,
        ]];
        $this->rememberIdempotent($request, $company, 200, $body);

        return new JsonResponse($body);
    }

    #[Route('/stock/transfer', name: 'api_stock_transfer', methods: ['POST'])]
    public function transfer(Request $request): JsonResponse
    {
        $this->requirePermission('stock.manage');
        $user = $this->currentUser();
        $company = $this->company();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $product = $this->findProductForPayload($payload, $company);
        $fromId = (int) ($payload['from_warehouse_id'] ?? $payload['fromWarehouseId'] ?? 0);
        $toId = (int) ($payload['to_warehouse_id'] ?? $payload['toWarehouseId'] ?? 0);
        $from = $this->em->getRepository(Warehouse::class)->find($fromId);
        $to = $this->em->getRepository(Warehouse::class)->find($toId);
        if (!$from || $from->company?->id !== $company->id) {
            throw new \DomainException('Dépôt source (from_warehouse_id) invalide.');
        }
        if (!$to || $to->company?->id !== $company->id) {
            throw new \DomainException('Dépôt de destination (to_warehouse_id) invalide.');
        }
        $quantity = $this->number($payload['quantity'] ?? null, 'La quantité');
        if ($quantity <= 0) {
            throw new \DomainException('La quantité à transférer doit être supérieure à zéro.');
        }
        $variant = null;
        $variantId = $this->optionalId($payload['variant_id'] ?? $payload['variantId'] ?? null);
        if ($variantId !== null) {
            $variant = $this->em->getRepository(ProductVariant::class)->find($variantId);
            if (!$variant || $variant->product?->id !== $product->id) {
                throw new \DomainException('Variante invalide pour cet article.');
            }
        }
        $reference = $this->stock->transfer($product, $from, $to, $quantity, $this->cleanString($payload['reason'] ?? null), $user, $variant);
        $body = ['data' => [
            'reference' => $reference,
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'from_warehouse_id' => $from->id,
            'to_warehouse_id' => $to->id,
            'quantity' => $quantity,
        ]];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $payload */
    private function findProductForPayload(array $payload, Company $company): Product
    {
        $id = (int) ($payload['product_id'] ?? $payload['productId'] ?? 0);
        $product = $id > 0 ? $this->em->getRepository(Product::class)->find($id) : null;
        if (!$product || $product->company?->id !== $company->id) {
            throw new \DomainException('product_id invalide : article introuvable dans la société active.');
        }

        return $product;
    }

    /** @param array<string, mixed> $payload */
    private function findWarehouseForPayload(array $payload, Company $company): Warehouse
    {
        $id = (int) ($payload['warehouse_id'] ?? $payload['warehouseId'] ?? 0);
        $warehouse = $id > 0 ? $this->em->getRepository(Warehouse::class)->find($id) : null;
        if (!$warehouse || $warehouse->company?->id !== $company->id) {
            throw new \DomainException('warehouse_id invalide : dépôt introuvable dans la société active.');
        }

        return $warehouse;
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (!is_numeric($value) || (int) $value <= 0) {
            throw new \DomainException('Identifiant invalide.');
        }

        return (int) $value;
    }

    private function assertDate(string $value, string $label): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            throw new \DomainException($label.' invalide (format AAAA-MM-JJ attendu).');
        }
    }

    /** @return array{0: int, 1: int} */
    private function pageParams(Request $request, int $defaultPerPage): array
    {
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = $request->query->getInt('per_page', $defaultPerPage);
        $perPage = min(200, max(1, $perPage));

        return [$page, $perPage];
    }
}
