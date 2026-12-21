<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\DocumentLine;
use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\DocumentService;
use App\Service\InvoiceService;
use App\Service\PaymentService;
use App\Service\PermissionService;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
class ApiController extends BaseController
{
    public const SALES_TYPES = ['quote', 'order', 'delivery', 'invoice', 'credit_note'];
    public const PURCHASE_TYPES = ['purchase_order', 'receipt'];

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
        private readonly DocumentService $documents,
        private readonly PaymentService $payments,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/me', name: 'api_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $permissions = [];
        foreach (PermissionService::PERMISSION_LABELS as $perm => $label) {
            if ($this->permissions->can($user, $perm)) {
                $permissions[] = $perm;
            }
        }

        $memberships = [];
        foreach ($this->companyContext->getChoices($user) as $choice) {
            $memberships[] = [
                'company_id' => $choice['company']->id,
                'company_name' => $choice['company']->name,
                'company_code' => $choice['company']->code,
                'currency' => $choice['company']->currency,
                'locale' => $choice['company']->locale,
                'role' => $choice['role'],
                'role_label' => $choice['roleLabel'],
                'primary' => $choice['primary'],
                'active' => $choice['company']->id === $company->id,
            ];
        }

        return new JsonResponse(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $this->companyContext->getRole($user),
            'role_label' => $this->companyContext->getRoleLabel($user),
            'primary_role' => $user->role,
            'color' => $user->color,
            'active' => $user->active,
            'locale' => $user->locale ?: $company->locale,
            'scoped_to_own' => $this->access->isScopedToOwn($user),
            'permissions' => $permissions,
            'last_login_at' => $user->lastLoginAt?->format(DATE_ATOM),
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'code' => $company->code,
                'currency' => $company->currency,
                'locale' => $company->locale,
                'default_tax_rate' => (float) $company->defaultTaxRate,
                'amount_decimals' => AmountService::decimalsFor($company),
                'rounding_mode' => AmountService::modeFor($company),
                'country' => $company->country,
                'email' => $company->email,
                'phone' => $company->phone,
            ],
            'memberships' => $memberships,
        ]]);
    }

    #[Route('/products', name: 'api_products', methods: ['GET'])]
    public function products(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'product.view')) {
            throw new AccessDeniedHttpException('Permission product.view requise.');
        }
        $company = $this->company();
        [$page, $perPage] = $this->pageParams($request, 24);
        $thirdParty = null;
        if ($this->inputInt($request, 'third_party_id')) {
            $thirdParty = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party_id'));
            if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
                throw new NotFoundHttpException('Tiers introuvable.');
            }
        }
        $warehouse = null;
        if ($this->inputInt($request, 'warehouse_id')) {
            $warehouse = $this->em->getRepository(Warehouse::class)->find($this->inputInt($request, 'warehouse_id'));
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                throw new NotFoundHttpException('Dépôt introuvable.');
            }
        }

        $qb = $this->em->createQueryBuilder()->from(Product::class, 'p')
            ->andWhere('p.company = :company')->setParameter('company', $company);
        $activeParam = (string) $request->query->get('active', '1');
        if ($activeParam !== 'all') {
            $qb->andWhere('p.active = :active')->setParameter('active', $activeParam !== '0');
        }
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(p.category, \'\')) LIKE :q OR LOWER(COALESCE(p.barcode, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($request->query->get('category')) {
            $qb->andWhere('p.category = :category')->setParameter('category', (string) $request->query->get('category'));
        }
        if (in_array($request->query->get('type'), ['stockable', 'service'], true)) {
            $qb->andWhere('p.type = :type')->setParameter('type', (string) $request->query->get('type'));
        }
        $total = (int) (clone $qb)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
        [$page, $offset] = $this->paginate($total, $page, $perPage);
        /** @var list<Product> $products */
        $products = $qb->select('p')->orderBy('p.name', 'ASC')->setFirstResult($offset)->setMaxResults($perPage)->getQuery()->getResult();

        $data = [];
        foreach ($products as $product) {
            $data[] = $this->presenter->product($product, $thirdParty, $warehouse);
        }

        return new JsonResponse(['data' => $data, 'meta' => $this->meta($total, $page, $perPage)]);
    }

    #[Route('/products/{id}', name: 'api_product_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function productShow(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'product.view')) {
            throw new AccessDeniedHttpException('Permission product.view requise.');
        }
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $thirdParty = null;
        if ($this->inputInt($request, 'third_party_id')) {
            $candidate = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party_id'));
            if ($candidate && $candidate->company?->id === $company->id) {
                $thirdParty = $candidate;
            }
        }
        $payload = $this->presenter->product($product, $thirdParty, null, true);

        return new JsonResponse(['data' => $payload]);
    }

    #[Route('/third-parties', name: 'api_third_parties', methods: ['GET'])]
    public function thirdParties(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'thirdparty.view')) {
            throw new AccessDeniedHttpException('Permission thirdparty.view requise.');
        }
        $company = $this->company();
        [$page, $perPage] = $this->pageParams($request, 24);
        $qb = $this->em->createQueryBuilder()->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $qb->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(t.name) LIKE :q OR LOWER(t.code) LIKE :q OR LOWER(COALESCE(t.email, \'\')) LIKE :q OR LOWER(COALESCE(t.city, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if (in_array($request->query->get('type'), ['customer', 'prospect', 'supplier'], true)) {
            $qb->andWhere('t.type = :type')->setParameter('type', (string) $request->query->get('type'));
        }
        if (in_array($request->query->get('status'), ['active', 'prospect', 'blocked', 'inactive'], true)) {
            $qb->andWhere('t.status = :status')->setParameter('status', (string) $request->query->get('status'));
        }
        $total = (int) (clone $qb)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        [$page, $offset] = $this->paginate($total, $page, $perPage);
        /** @var list<ThirdParty> $thirdParties */
        $thirdParties = $qb->select('t', 'o')->leftJoin('t.owner', 'o')->orderBy('t.name', 'ASC')
            ->setFirstResult($offset)->setMaxResults($perPage)->getQuery()->getResult();
        $data = [];
        foreach ($thirdParties as $tp) {
            $data[] = $this->presenter->thirdParty($tp);
        }

        return new JsonResponse(['data' => $data, 'meta' => $this->meta($total, $page, $perPage)]);
    }

    #[Route('/third-parties/{id}', name: 'api_third_party_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function thirdPartyShow(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'thirdparty.view')) {
            throw new AccessDeniedHttpException('Permission thirdparty.view requise.');
        }
        $company = $this->company();
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Tiers introuvable.');
        }
        if (!$this->access->canAccessThirdParty($user, $tp)) {
            throw new AccessDeniedHttpException('Ce tiers n’est pas dans votre portefeuille.');
        }
        $payload = $this->presenter->thirdParty($tp);
        if ($this->permissions->can($user, 'finance.view') && $tp->isCustomer()) {
            $payload = array_merge($payload, $this->presenter->thirdPartyFinance($tp));
        }

        return new JsonResponse(['data' => $payload]);
    }

    #[Route('/documents', name: 'api_documents', methods: ['GET'])]
    public function documents(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $allowed = [];
        if ($this->permissions->can($user, 'sales.view')) {
            $allowed = array_merge($allowed, self::SALES_TYPES);
        }
        if ($this->permissions->can($user, 'purchase.view')) {
            $allowed = array_merge($allowed, self::PURCHASE_TYPES);
        }
        if (!$allowed) {
            throw new AccessDeniedHttpException('Aucune permission de consultation des documents.');
        }
        $type = (string) $request->query->get('type', '');
        if ($type !== '') {
            if (!isset(CommercialDocument::TYPE_LABELS[$type])) {
                throw new \DomainException('Type de document invalide.');
            }
            if (!in_array($type, $allowed, true)) {
                throw new AccessDeniedHttpException('Vous n’avez pas accès à ce type de document.');
            }
            $types = [$type];
        } else {
            $types = $allowed;
        }
        [$page, $perPage] = $this->pageParams($request, 20);

        $qb = $this->em->createQueryBuilder()->from(CommercialDocument::class, 'd')->join('d.thirdParty', 't')
            ->andWhere('d.company = :company')->andWhere('d.type IN (:types)')
            ->setParameter('company', $company)->setParameter('types', $types);
        if ($this->access->isScopedToOwn($user)) {
            $qb->andWhere('d.owner = :me')->setParameter('me', $user);
        }
        $status = (string) $request->query->get('status', '');
        if ($status !== '') {
            if (!isset(CommercialDocument::STATUS_LABELS[$status])) {
                throw new \DomainException('Statut invalide.');
            }
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }
        if ($this->inputInt($request, 'third_party_id')) {
            $qb->andWhere('d.thirdParty = :tp')->setParameter('tp', $this->inputInt($request, 'third_party_id'));
        }
        $q = trim((string) $request->query->get('q', ''));
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(d.number) LIKE :q OR LOWER(COALESCE(d.reference, \'\')) LIKE :q OR LOWER(t.name) LIKE :q')->setParameter('q', $term);
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $op) {
            $value = trim((string) $request->query->get($param, ''));
            if ($value !== '') {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new \DomainException(sprintf('Paramètre %s invalide (format AAAA-MM-JJ attendu).', $param));
                }
                $qb->andWhere('d.issueDate '.$op.' :'.$param)->setParameter($param, $date);
            }
        }
        $total = (int) (clone $qb)->select('COUNT(d.id)')->getQuery()->getSingleScalarResult();
        [$page, $offset] = $this->paginate($total, $page, $perPage);
        $qb->select('d', 't', 'o', 'w')->leftJoin('d.owner', 'o')->leftJoin('d.warehouse', 'w');
        match ((string) $request->query->get('sort', 'date_desc')) {
            'date_asc' => $qb->orderBy('d.issueDate', 'ASC')->addOrderBy('d.id', 'ASC'),
            'amount_desc' => $qb->orderBy('d.total', 'DESC')->addOrderBy('d.id', 'DESC'),
            'amount_asc' => $qb->orderBy('d.total', 'ASC')->addOrderBy('d.id', 'DESC'),
            'recent' => $qb->orderBy('d.updatedAt', 'DESC')->addOrderBy('d.id', 'DESC'),
            default => $qb->orderBy('d.issueDate', 'DESC')->addOrderBy('d.id', 'DESC'),
        };
        /** @var list<CommercialDocument> $docs */
        $docs = $qb->setFirstResult($offset)->setMaxResults($perPage)->getQuery()->getResult();
        $data = [];
        foreach ($docs as $doc) {
            $data[] = $this->presenter->document($doc, false, false);
        }

        return new JsonResponse(['data' => $data, 'meta' => $this->meta($total, $page, $perPage)]);
    }

    #[Route('/documents/{id}', name: 'api_document_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function documentShow(int $id): JsonResponse
    {
        $user = $this->currentUser();
        $company = $this->company();
        $doc = $this->em->getRepository(CommercialDocument::class)->find($id);
        if (!$doc || $doc->company?->id !== $company->id) {
            throw new NotFoundHttpException('Document introuvable.');
        }
        $perm = $doc->isPurchase() ? 'purchase.view' : 'sales.view';
        if (!$this->permissions->can($user, $perm)) {
            throw new AccessDeniedHttpException('Permission insuffisante pour ce document.');
        }
        if (!$this->access->canAccessDocument($user, $doc)) {
            throw new AccessDeniedHttpException('Ce document n’est pas dans votre périmètre.');
        }
        $payload = $this->presenter->document($doc, true, true);
        $targetType = $this->documents->getTargetType($doc);
        if ($targetType) {
            $payload['transform'] = [
                'target_type' => $targetType,
                'target_type_label' => CommercialDocument::TYPE_LABELS[$targetType] ?? $targetType,
                'possible' => $this->documents->canTransform($doc),
                'hint' => $this->documents->getTransformHint($doc),
                'remaining_lines' => array_map(fn ($row) => [
                    'line_id' => $row['line']->id,
                    'designation' => $row['line']->designation,
                    'unit' => $row['line']->unit,
                    'quantity' => (float) $row['line']->quantity,
                    'remaining' => $row['remaining'],
                ], $this->documents->getRemainingLines($doc, $targetType)),
            ];
        }

        return new JsonResponse(['data' => $payload]);
    }

    #[Route('/stock', name: 'api_stock', methods: ['GET'])]
    public function stock(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'stock.view')) {
            throw new AccessDeniedHttpException('Permission stock.view requise.');
        }
        $company = $this->company();
        $warehouseId = $this->inputInt($request, 'warehouse_id', 0);
        $productId = $this->inputInt($request, 'product_id', 0);
        $q = trim((string) $request->query->get('q', ''));
        $onlyLow = $request->query->getBoolean('low');

        /** @var list<Warehouse> $allWarehouses */
        $allWarehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
        $selectedWarehouse = null;
        if ($warehouseId > 0) {
            foreach ($allWarehouses as $w) {
                if ($w->id === $warehouseId) {
                    $selectedWarehouse = $w;
                }
            }
            if (!$selectedWarehouse) {
                throw new NotFoundHttpException('Dépôt introuvable.');
            }
        }
        $columns = $selectedWarehouse ? [$selectedWarehouse] : $allWarehouses;

        $qb = $this->em->createQueryBuilder()->select('p')->from(Product::class, 'p')
            ->andWhere('p.company = :company')->andWhere('p.type = :type')->andWhere('p.active = true')
            ->setParameter('company', $company)->setParameter('type', 'stockable')->orderBy('p.name', 'ASC');
        if ($productId > 0) {
            $qb->andWhere('p.id = :pid')->setParameter('pid', $productId);
        }
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(p.category, \'\')) LIKE :q')->setParameter('q', $term);
        }
        $rows = [];
        $totalValue = 0.0;
        $lowCount = 0;
        /** @var Product $product */
        foreach ($qb->getQuery()->getResult() as $product) {
            $levels = [];
            $totalPhysical = 0.0;
            $totalReserved = 0.0;
            $totalAvailable = 0.0;
            foreach ($allWarehouses as $w) {
                $level = $this->stock->getLevel($product, $w);
                $physical = $level ? $level->getQuantityFloat() : 0.0;
                $reserved = $level ? $level->getReservedFloat() : 0.0;
                $available = round($physical - $reserved, 3);
                if ($selectedWarehouse && $selectedWarehouse->id !== $w->id) {
                    continue;
                }
                $levels[] = [
                    'warehouse_id' => $w->id,
                    'warehouse_code' => $w->code,
                    'warehouse_name' => $w->name,
                    'physical' => round($physical, 3),
                    'reserved' => round($reserved, 3),
                    'available' => $available,
                ];
                $totalPhysical += $physical;
                $totalReserved += $reserved;
                $totalAvailable += $physical - $reserved;
            }
            $low = round($totalAvailable, 3) <= (float) $product->minStock;
            if ($onlyLow && !$low) {
                continue;
            }
            if ($low) {
                $lowCount++;
            }
            $value = $totalPhysical * $product->getValuationCost();
            $totalValue += $value;
            $rows[] = [
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->category,
                'unit' => $product->unit,
                'valuation_method' => $product->valuationMethod,
                'value_cost' => $product->getValuationCost(),
                'min_stock' => (float) $product->minStock,
                'physical' => round($totalPhysical, 3),
                'reserved' => round($totalReserved, 3),
                'available' => round($totalAvailable, 3),
                'low' => $low,
                'stock_value' => AmountService::roundForCompany($company, $value),
                'levels' => $levels,
            ];
        }

        return new JsonResponse([
            'data' => $rows,
            'meta' => [
                'warehouses' => array_map(fn (Warehouse $w) => ['id' => $w->id, 'code' => $w->code, 'name' => $w->name, 'type' => $w->type, 'active' => $w->active], $allWarehouses),
                'totals' => [
                    'products' => count($rows),
                    'low_stock' => $lowCount,
                    'stock_value' => AmountService::roundForCompany($company, $totalValue),
                    'units' => round(array_sum(array_column($rows, 'physical')), 3),
                ],
            ],
        ]);
    }

    #[Route('/payments', name: 'api_payments', methods: ['GET'])]
    public function paymentsList(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'finance.view')) {
            throw new AccessDeniedHttpException('Permission finance.view requise.');
        }
        $company = $this->company();
        [$page, $perPage] = $this->pageParams($request, 20);
        $qb = $this->em->createQueryBuilder()->from(Payment::class, 'p')->join('p.thirdParty', 't')
            ->andWhere('p.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $qb->andWhere('t.owner = :me')->setParameter('me', $user);
        }
        if ($this->inputInt($request, 'third_party_id')) {
            $qb->andWhere('p.thirdParty = :tp')->setParameter('tp', $this->inputInt($request, 'third_party_id'));
        }
        $total = (int) (clone $qb)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
        [$page, $offset] = $this->paginate($total, $page, $perPage);
        /** @var list<Payment> $payments */
        $payments = $qb->select('p', 't', 'a', 'i', 'u')->leftJoin('p.allocations', 'a')->leftJoin('a.document', 'i')->leftJoin('p.createdBy', 'u')
            ->orderBy('p.date', 'DESC')->addOrderBy('p.id', 'DESC')->setFirstResult($offset)->setMaxResults($perPage)->getQuery()->getResult();
        $data = array_map(fn (Payment $p) => $this->presenter->payment($p), $payments);

        return new JsonResponse(['data' => $data, 'meta' => $this->meta($total, $page, $perPage)]);
    }

    #[Route('/payments/{id}', name: 'api_payment_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function paymentShow(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'finance.view')) {
            throw new AccessDeniedHttpException('Permission finance.view requise.');
        }
        $company = $this->company();
        $payment = $this->em->getRepository(Payment::class)->find($id);
        if (!$payment || $payment->company?->id !== $company->id) {
            throw new NotFoundHttpException('Règlement introuvable.');
        }
        if (!$this->access->canAccessPayment($user, $payment)) {
            throw new AccessDeniedHttpException('Ce règlement n’est pas dans votre périmètre.');
        }

        return new JsonResponse(['data' => $this->presenter->payment($payment)]);
    }

    #[Route('/payments', name: 'api_payments_create', methods: ['POST'])]
    public function createPayment(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'finance.manage')) {
            throw new AccessDeniedHttpException('Permission finance.manage requise pour enregistrer un règlement.');
        }
        $company = $this->company();

        $content = trim($request->getContent());
        if ($content !== '') {
            $decoded = json_decode($content, true);
            if (!is_array($decoded)) {
                throw new BadRequestHttpException('Corps de requête JSON invalide.');
            }
            $payload = $decoded;
        } else {
            $payload = $request->request->all();
        }

        $idemKey = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($idemKey !== '') {
            if (mb_strlen($idemKey) > 100) {
                throw new \DomainException('La clé d’idempotence ne doit pas dépasser 100 caractères.');
            }
            $existing = $this->em->getRepository(IdempotencyKey::class)->findOneBy(['idemKey' => $idemKey]);
            if ($existing) {
                if ($existing->company?->id !== $company->id) {
                    return new JsonResponse(['error' => 'idempotency_conflict', 'message' => 'Clé d’idempotence déjà utilisée.'], 409);
                }

                return new JsonResponse($existing->responseBody, $existing->responseCode, ['Idempotent-Replayed' => 'true']);
            }
        }

        $thirdPartyId = (int) ($payload['third_party_id'] ?? 0);
        $thirdParty = $thirdPartyId > 0 ? $this->em->getRepository(ThirdParty::class)->find($thirdPartyId) : null;
        if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
            throw new \DomainException('third_party_id invalide : client introuvable.');
        }
        if (!$thirdParty->isCustomer()) {
            throw new \DomainException('Un règlement client doit être rattaché à un client.');
        }
        $dateRaw = isset($payload['date']) && $payload['date'] !== '' ? (string) $payload['date'] : (new \DateTimeImmutable('today'))->format('Y-m-d');
        $dateObj = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $dateRaw) {
            throw new \DomainException('Date invalide : format attendu AAAA-MM-JJ.');
        }
        $allocations = [];
        $rawAllocations = $payload['allocations'] ?? [];
        if (!is_array($rawAllocations)) {
            throw new \DomainException('Le champ allocations doit être un objet { document_id: montant } ou une liste.');
        }
        foreach ($rawAllocations as $key => $entry) {
            if (is_array($entry)) {
                $documentId = (int) ($entry['invoice_id'] ?? $entry['document_id'] ?? $entry['invoice'] ?? $entry['delivery_id'] ?? $entry['delivery'] ?? 0);
                $amount = $entry['amount'] ?? 0;
            } else {
                $documentId = (int) $key;
                $amount = $entry;
            }
            if ($documentId <= 0 || !is_scalar($amount)) {
                throw new \DomainException('Affectation invalide dans allocations.');
            }
            $allocations[$documentId] = (string) $amount;
        }

        $data = [
            'amount' => $payload['amount'] ?? 0,
            'method' => (string) ($payload['method'] ?? 'virement'),
            'date' => $dateRaw,
            'reference' => isset($payload['reference']) ? (string) $payload['reference'] : null,
            'notes' => isset($payload['notes']) ? (string) $payload['notes'] : null,
        ];
        if (!is_numeric(str_replace(',', '.', (string) $data['amount']))) {
            throw new \DomainException('Le montant doit être un nombre.');
        }

        $payment = $this->payments->recordPayment($company, $thirdParty, $user, $data, $allocations);
        $responseData = ['data' => $this->presenter->payment($payment)];
        $this->audit->log('api', 'payment', $payment->id, sprintf('Règlement %s créé via l’API%s', $payment->number, $idemKey !== '' ? ' (Idempotency-Key: '.$idemKey.')' : ''), [
            'payment' => $payment->number,
            'idempotency_key' => $idemKey !== '' ? $idemKey : null,
        ]);

        if ($idemKey !== '') {
            $record = new IdempotencyKey();
            $record->company = $company;
            $record->user = $user;
            $record->idemKey = $idemKey;
            $record->responseCode = 201;
            $record->responseBody = $responseData;
            $this->em->persist($record);
            $this->em->flush();
        }

        return new JsonResponse($responseData, 201, ['Location' => '/api/v1/payments/'.$payment->id]);
    }

    /** @return array{0: int, 1: int} */
    private function pageParams(Request $request, int $defaultPerPage): array
    {
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = $this->inputInt($request, 'per_page', $defaultPerPage);
        $perPage = min(100, max(1, $perPage));

        return [$page, $perPage];
    }

    /** @return array{0: int, 1: int} */
    private function paginate(int $total, int $page, int $perPage): array
    {
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);

        return [$page, ($page - 1) * $perPage];
    }

    private function meta(int $total, int $page, int $perPage): array
    {
        return [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }
}
