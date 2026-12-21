<?php

namespace App\Controller;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\DocumentLine;
use App\Entity\Opportunity;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\ApiPresenter;
use App\Service\AuditService;
use App\Service\NumberGenerator;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1 — écriture du référentiel : tiers, articles et variantes.
 */
#[Route('/api/v1')]
class ApiCatalogWriteController extends BaseController
{
    use ApiConcern;

    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly NumberGenerator $numbers,
        private readonly ApiPresenter $presenter,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ------------------------------------------------------------------
    // Tiers
    // ------------------------------------------------------------------

    #[Route('/third-parties', name: 'api_third_parties_create', methods: ['POST'])]
    public function createThirdParty(Request $request): JsonResponse
    {
        $this->requirePermission('thirdparty.manage');
        $company = $this->company();
        $user = $this->currentUser();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->thirdPartyMap(), [
            'name' => '', 'type' => 'customer', 'status' => null, 'legalForm' => '', 'email' => '', 'phone' => '',
            'address' => '', 'postalCode' => '', 'city' => '', 'country' => 'France', 'taxId' => '', 'contactName' => '',
            'category' => '', 'segment' => '', 'source' => '', 'notes' => '', 'paymentTerms' => 30,
            'creditLimit' => 0, 'discountPercent' => 0, 'owner_id' => null, 'code' => '',
        ]);
        $normalized = $this->normalizeThirdParty($data);
        $this->validateThirdParty($normalized, $company, null, false);
        $codeRaw = strtoupper(trim((string) ($normalized['code'] ?? '')));
        if ($codeRaw !== '') {
            if (!preg_match('/^[A-Z0-9_-]{2,30}$/', $codeRaw)) {
                throw new \DomainException('Le code tiers doit contenir 2 à 30 caractères (majuscules, chiffres, - ou _).');
            }
            if ($this->em->getRepository(ThirdParty::class)->findOneBy(['company' => $company, 'code' => $codeRaw])) {
                throw new \DomainException('Ce code tiers est déjà utilisé dans la société.');
            }
        }

        $tp = new ThirdParty();
        $tp->company = $company;
        $tp->code = $codeRaw !== '' ? $codeRaw : $this->numbers->generate($company, $normalized['type']);
        $tp->createdAt = new \DateTimeImmutable();
        $tp->updatedAt = $tp->createdAt;
        $this->fillThirdParty($tp, $normalized, $user, $company, null);
        $this->em->persist($tp);
        $this->em->flush();
        $this->audit->log('create', 'third_party', $tp->id, sprintf('Création du tiers %s — %s (API)', $tp->code, $tp->name), [
            'type' => $tp->type,
            'status' => $tp->status,
        ], $user, $company);

        $body = ['data' => $this->presenter->thirdParty($tp)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/third-parties/'.$tp->id]);
    }

    #[Route('/third-parties/{id}', name: 'api_third_parties_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function updateThirdParty(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('thirdparty.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $tp = $this->findThirdParty($id, $company);
        $this->access->assertThirdPartyAccess($user, $tp);
        $hasDocs = $this->countFor(CommercialDocument::class, ['thirdParty' => $tp]) > 0;
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->thirdPartyMap(), $this->thirdPartyFromEntity($tp));
        unset($data['code']);
        $normalized = $this->normalizeThirdParty($data);
        $this->validateThirdParty($normalized, $company, $tp, $hasDocs);
        if ($hasDocs) {
            $normalized['type'] = $tp->type;
        }
        $normalized['owner_id'] = array_key_exists('owner_id', $payload) || array_key_exists('ownerId', $payload)
            ? $normalized['owner_id']
            : $tp->owner?->id;
        $this->fillThirdParty($tp, $normalized, $user, $company, $tp->owner);
        $tp->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'third_party', $tp->id, sprintf('Modification du tiers %s — %s (API)', $tp->code, $tp->name), [
            'type' => $tp->type,
            'status' => $tp->status,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->thirdParty($tp)]);
    }

    #[Route('/third-parties/{id}', name: 'api_third_parties_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deleteThirdParty(int $id): JsonResponse
    {
        $this->requirePermission('thirdparty.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $tp = $this->findThirdParty($id, $company);
        $this->access->assertThirdPartyAccess($user, $tp);
        $usage = $this->countFor(CommercialDocument::class, ['thirdParty' => $tp])
            + $this->countFor(Payment::class, ['thirdParty' => $tp])
            + $this->countFor(Opportunity::class, ['thirdParty' => $tp])
            + $this->countFor(Activity::class, ['thirdParty' => $tp]);
        if ($usage > 0) {
            throw new \DomainException('Ce tiers est utilisé par des documents, règlements ou éléments CRM : il ne peut pas être supprimé.');
        }
        $label = $tp->name.' ('.$tp->code.')';
        $tpId = $tp->id;
        $this->em->remove($tp);
        $this->em->flush();
        $this->audit->log('delete', 'third_party', $tpId, sprintf('Suppression du tiers %s (API)', $label), [], $user, $company);

        return new JsonResponse(null, 204);
    }

    // ------------------------------------------------------------------
    // Articles
    // ------------------------------------------------------------------

    #[Route('/products', name: 'api_products_create', methods: ['POST'])]
    public function createProduct(Request $request): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->productMap(), [
            'sku' => '', 'name' => '', 'description' => '', 'category' => '', 'type' => 'stockable', 'unit' => 'u',
            'barcode' => '', 'purchaseCost' => '0', 'salePrice' => '0', 'taxRate' => (string) $company->defaultTaxRate,
            'minStock' => '0', 'supplierId' => null, 'active' => true,
            'valuationMethod' => $company->defaultValuationMethod, 'tracking' => 'none',
            'hasVariants' => false, 'variantAttributes' => [],
        ]);
        $normalized = $this->normalizeProduct($data);
        $this->validateProduct($normalized, $company, null);

        $product = new Product();
        $product->company = $company;
        $product->createdAt = new \DateTimeImmutable();
        $this->fillProduct($product, $normalized);
        $this->em->persist($product);
        $this->em->flush();
        $this->audit->log('create', 'product', $product->id, sprintf('Création de l’article %s — %s (API)', $product->sku, $product->name), [
            'salePrice' => $product->salePrice,
            'purchaseCost' => $product->purchaseCost,
            'valuationMethod' => $product->valuationMethod,
        ], $user, $company);

        $body = ['data' => $this->presenter->product($product, null, null, true)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/products/'.$product->id]);
    }

    #[Route('/products/{id}', name: 'api_products_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+'])]
    public function updateProduct(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $product = $this->findProduct($id, $company);
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->productMap(), $this->productFromEntity($product));
        $normalized = $this->normalizeProduct($data);
        $this->validateProduct($normalized, $company, $product);
        $this->fillProduct($product, $normalized);
        $this->em->flush();
        $this->audit->log('update', 'product', $product->id, sprintf('Modification de l’article %s — %s (API)', $product->sku, $product->name), [
            'salePrice' => $product->salePrice,
            'purchaseCost' => $product->purchaseCost,
            'valuationMethod' => $product->valuationMethod,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->product($product, null, null, true)]);
    }

    #[Route('/products/{id}', name: 'api_products_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function deleteProduct(int $id): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $product = $this->findProduct($id, $company);
        foreach ($this->em->getRepository(StockLevel::class)->findBy(['product' => $product]) as $level) {
            if ($level->getQuantityFloat() > 0.0005 || $level->getReservedFloat() > 0.0005) {
                throw new \DomainException('Impossible de supprimer un article encore en stock ou réservé.');
            }
        }
        $usage = $this->countFor(DocumentLine::class, ['product' => $product])
            + $this->countFor(StockMovement::class, ['product' => $product])
            + $this->countFor(StockLot::class, ['product' => $product]);
        if ($usage > 0) {
            throw new \DomainException('Cet article est utilisé par des documents ou des mouvements de stock : il ne peut pas être supprimé.');
        }
        $label = $product->sku.' — '.$product->name;
        $productId = $product->id;
        $this->em->remove($product);
        $this->em->flush();
        $this->audit->log('delete', 'product', $productId, sprintf('Suppression de l’article %s (API)', $label), [], $user, $company);

        return new JsonResponse(null, 204);
    }

    // ------------------------------------------------------------------
    // Variantes
    // ------------------------------------------------------------------

    #[Route('/products/{id}/variants', name: 'api_product_variants_create', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function createVariant(int $id, Request $request): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $product = $this->findProduct($id, $company);
        if ($replay = $this->replayIdempotent($request, $company)) {
            return $replay;
        }
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->variantMap(), [
            'sku' => '', 'name' => '', 'attributes' => null, 'barcode' => '',
            'salePrice' => null, 'purchaseCost' => null, 'active' => true,
        ]);
        $normalized = $this->normalizeVariant($data);
        $this->validateVariant($normalized, $product, null);

        $variant = new ProductVariant();
        $variant->company = $company;
        $variant->product = $product;
        $variant->createdAt = new \DateTimeImmutable();
        $this->fillVariant($variant, $normalized);
        $product->hasVariants = true;
        $this->em->persist($variant);
        $this->em->flush();
        $this->audit->log('create', 'product_variant', $variant->id, sprintf('Création de la variante %s de %s (API)', $variant->sku, $product->name), [
            'product' => $product->sku,
            'attributes' => $variant->attributes,
            'sale_price' => $variant->salePrice,
        ], $user, $company);

        $body = ['data' => $this->presenter->variant($variant)];
        $this->rememberIdempotent($request, $company, 201, $body);

        return new JsonResponse($body, 201, ['Location' => '/api/v1/products/'.$product->id.'/variants/'.$variant->id]);
    }

    #[Route('/products/{id}/variants/{variant}', name: 'api_product_variants_update', methods: ['PATCH', 'PUT'], requirements: ['id' => '\d+', 'variant' => '\d+'])]
    public function updateVariant(int $id, int $variant, Request $request): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $product = $this->findProduct($id, $company);
        $entity = $this->findVariant($product, $variant);
        $payload = $this->payload($request);
        $data = $this->mergeFields($payload, $this->variantMap(), $this->variantFromEntity($entity));
        $normalized = $this->normalizeVariant($data);
        $this->validateVariant($normalized, $product, $entity);
        $this->fillVariant($entity, $normalized);
        $this->em->flush();
        $this->audit->log('update', 'product_variant', $entity->id, sprintf('Modification de la variante %s de %s (API)', $entity->sku, $product->name), [
            'product' => $product->sku,
            'attributes' => $entity->attributes,
            'sale_price' => $entity->salePrice,
        ], $user, $company);

        return new JsonResponse(['data' => $this->presenter->variant($entity)]);
    }

    #[Route('/products/{id}/variants/{variant}', name: 'api_product_variants_delete', methods: ['DELETE'], requirements: ['id' => '\d+', 'variant' => '\d+'])]
    public function deleteVariant(int $id, int $variant): JsonResponse
    {
        $this->requirePermission('product.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $product = $this->findProduct($id, $company);
        $entity = $this->findVariant($product, $variant);
        foreach ($this->em->getRepository(StockLevel::class)->findBy(['variant' => $entity]) as $level) {
            if ($level->getQuantityFloat() > 0.0005 || $level->getReservedFloat() > 0.0005) {
                throw new \DomainException('Impossible de supprimer une variante encore en stock ou réservée.');
            }
        }
        if ($this->countFor(StockMovement::class, ['variant' => $entity]) > 0) {
            throw new \DomainException('Cette variante possède un historique de mouvements de stock : elle ne peut pas être supprimée.');
        }
        $sku = $entity->sku;
        $entityId = $entity->id;
        $this->em->remove($entity);
        $this->em->flush();
        $this->audit->log('delete', 'product_variant', $entityId, sprintf('Suppression de la variante %s de %s (API)', $sku, $product->name), [], $user, $company);

        return new JsonResponse(null, 204);
    }

    // ------------------------------------------------------------------
    // Chargement & contrôles
    // ------------------------------------------------------------------

    private function findThirdParty(int $id, Company $company): ThirdParty
    {
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Tiers introuvable.');
        }

        return $tp;
    }

    private function findProduct(int $id, Company $company): Product
    {
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }

        return $product;
    }

    private function findVariant(Product $product, int $variantId): ProductVariant
    {
        $variant = $this->em->getRepository(ProductVariant::class)->find($variantId);
        if (!$variant || $variant->product?->id !== $product->id) {
            throw new NotFoundHttpException('Variante introuvable.');
        }

        return $variant;
    }

    /** @param array<string, mixed> $criteria */
    private function countFor(string $entityClass, array $criteria): int
    {
        return (int) $this->em->getRepository($entityClass)->count($criteria);
    }

    /** @param array<string, mixed> $payload
     *  @param array<string, list<string>> $map
     *  @param array<string, mixed> $base
     *  @return array<string, mixed> */
    private function mergeFields(array $payload, array $map, array $base): array
    {
        $out = $base;
        foreach ($map as $field => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $payload)) {
                    $out[$field] = $payload[$key];
                    break;
                }
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private function thirdPartyMap(): array
    {
        return [
            'name' => ['name'],
            'type' => ['type'],
            'status' => ['status'],
            'legalForm' => ['legal_form', 'legalForm'],
            'email' => ['email'],
            'phone' => ['phone'],
            'address' => ['address'],
            'postalCode' => ['postal_code', 'postalCode'],
            'city' => ['city'],
            'country' => ['country'],
            'taxId' => ['tax_id', 'taxId'],
            'contactName' => ['contact_name', 'contactName'],
            'category' => ['category'],
            'segment' => ['segment'],
            'source' => ['source'],
            'notes' => ['notes'],
            'paymentTerms' => ['payment_terms', 'paymentTerms'],
            'creditLimit' => ['credit_limit', 'creditLimit'],
            'discountPercent' => ['discount_percent', 'discountPercent'],
            'owner_id' => ['owner_id', 'ownerId'],
            'code' => ['code'],
        ];
    }

    /** @return array<string, mixed> */
    private function thirdPartyFromEntity(ThirdParty $tp): array
    {
        return [
            'name' => $tp->name, 'type' => $tp->type, 'status' => $tp->status, 'legalForm' => $tp->legalForm ?? '',
            'email' => $tp->email ?? '', 'phone' => $tp->phone ?? '', 'address' => $tp->address ?? '',
            'postalCode' => $tp->postalCode ?? '', 'city' => $tp->city ?? '', 'country' => $tp->country ?? '',
            'taxId' => $tp->taxId ?? '', 'contactName' => $tp->contactName ?? '', 'category' => $tp->category ?? '',
            'segment' => $tp->segment ?? '', 'source' => $tp->source ?? '', 'notes' => $tp->notes ?? '',
            'paymentTerms' => $tp->paymentTerms, 'creditLimit' => (float) $tp->creditLimit,
            'discountPercent' => (float) $tp->discountPercent, 'owner_id' => $tp->owner?->id,
        ];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function normalizeThirdParty(array $data): array
    {
        $type = trim((string) ($data['type'] ?? 'customer'));
        $status = trim((string) ($data['status'] ?? ''));
        $termsRaw = $data['paymentTerms'] ?? 30;
        $credit = $this->number($data['creditLimit'] ?? 0, 'Le plafond d’encours');
        $discount = $this->number($data['discountPercent'] ?? 0, 'La remise contractuelle');
        $ownerId = $data['owner_id'] ?? null;
        if ($ownerId === '' || $ownerId === 0 || $ownerId === '0') {
            $ownerId = null;
        }

        return [
            'code' => trim((string) ($data['code'] ?? '')),
            'name' => trim((string) ($data['name'] ?? '')),
            'type' => $type !== '' ? $type : 'customer',
            'status' => $status !== '' ? $status : ($type === 'prospect' ? 'prospect' : 'active'),
            'legalForm' => trim((string) ($data['legalForm'] ?? '')),
            'email' => trim((string) ($data['email'] ?? '')),
            'phone' => trim((string) ($data['phone'] ?? '')),
            'address' => trim((string) ($data['address'] ?? '')),
            'postalCode' => trim((string) ($data['postalCode'] ?? '')),
            'city' => trim((string) ($data['city'] ?? '')),
            'country' => trim((string) ($data['country'] ?? '')),
            'taxId' => trim((string) ($data['taxId'] ?? '')),
            'contactName' => trim((string) ($data['contactName'] ?? '')),
            'category' => trim((string) ($data['category'] ?? '')),
            'segment' => trim((string) ($data['segment'] ?? '')),
            'source' => trim((string) ($data['source'] ?? '')),
            'notes' => trim((string) ($data['notes'] ?? '')),
            'paymentTerms' => $termsRaw === '' || $termsRaw === null ? 30 : (int) $this->number($termsRaw, 'Le délai de paiement'),
            'creditLimit' => $credit,
            'discountPercent' => $discount,
            'owner_id' => $ownerId !== null ? (int) $ownerId : null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function validateThirdParty(array $data, Company $company, ?ThirdParty $existing, bool $hasDocs): void
    {
        if ($data['name'] === '') {
            throw new \DomainException('La raison sociale (name) est obligatoire.');
        }
        if (!isset(ThirdParty::TYPES[$data['type']])) {
            throw new \DomainException('Type de tiers invalide (customer, prospect ou supplier).');
        }
        if (!isset(ThirdParty::STATUSES[$data['status']])) {
            throw new \DomainException('Statut de tiers invalide (active, prospect, blocked ou inactive).');
        }
        if ($existing && $hasDocs && $data['type'] !== $existing->type) {
            throw new \DomainException('Le type ne peut pas être modifié car des documents sont déjà rattachés à ce tiers.');
        }
        if ($data['email'] !== '' && filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException('Adresse e-mail invalide.');
        }
        if ($data['paymentTerms'] < 0 || $data['paymentTerms'] > 365) {
            throw new \DomainException('Le délai de paiement doit être compris entre 0 et 365 jours.');
        }
        if ($data['creditLimit'] < 0) {
            throw new \DomainException('Le plafond d’encours doit être positif ou nul.');
        }
        if ($data['discountPercent'] < 0 || $data['discountPercent'] > 100) {
            throw new \DomainException('La remise contractuelle doit être comprise entre 0 et 100 %.');
        }
        if ($data['owner_id'] !== null) {
            $owner = $this->em->getRepository(User::class)->find($data['owner_id']);
            if (!$owner || $owner->company?->id !== $company->id || !$owner->active) {
                throw new \DomainException('Commercial responsable (owner_id) invalide ou hors société.');
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function fillThirdParty(ThirdParty $tp, array $data, User $user, Company $company, ?User $existingOwner): void
    {
        $tp->name = $data['name'];
        $tp->type = $data['type'];
        $tp->status = $data['status'];
        $tp->legalForm = $data['legalForm'] !== '' ? $data['legalForm'] : null;
        $tp->email = $data['email'] !== '' ? $data['email'] : null;
        $tp->phone = $data['phone'] !== '' ? $data['phone'] : null;
        $tp->address = $data['address'] !== '' ? $data['address'] : null;
        $tp->postalCode = $data['postalCode'] !== '' ? $data['postalCode'] : null;
        $tp->city = $data['city'] !== '' ? $data['city'] : null;
        $tp->country = $data['country'] !== '' ? $data['country'] : null;
        $tp->taxId = $data['taxId'] !== '' ? $data['taxId'] : null;
        $tp->contactName = $data['contactName'] !== '' ? $data['contactName'] : null;
        $tp->category = $data['category'] !== '' ? $data['category'] : null;
        $tp->segment = $data['segment'] !== '' ? $data['segment'] : null;
        $tp->source = $data['source'] !== '' ? $data['source'] : null;
        $tp->notes = $data['notes'] !== '' ? $data['notes'] : null;
        $tp->paymentTerms = (int) $data['paymentTerms'];
        $tp->creditLimit = number_format((float) $data['creditLimit'], 2, '.', '');
        $tp->discountPercent = number_format((float) $data['discountPercent'], 2, '.', '');

        if ($this->companyContext->getRole($user) === 'commercial') {
            $tp->owner = $user;
        } elseif ($data['owner_id'] !== null) {
            $owner = $this->em->getRepository(User::class)->find((int) $data['owner_id']);
            if ($owner && $owner->company?->id === $company->id) {
                $tp->owner = $owner;
            }
        } elseif (!$tp->owner) {
            $tp->owner = $existingOwner ?? $user;
        }
    }

    /** @return array<string, list<string>> */
    private function productMap(): array
    {
        return [
            'sku' => ['sku'],
            'name' => ['name'],
            'description' => ['description'],
            'category' => ['category'],
            'type' => ['type'],
            'unit' => ['unit'],
            'barcode' => ['barcode'],
            'purchaseCost' => ['purchase_cost', 'purchaseCost'],
            'salePrice' => ['sale_price', 'salePrice'],
            'taxRate' => ['tax_rate', 'taxRate'],
            'minStock' => ['min_stock', 'minStock'],
            'supplierId' => ['supplier_id', 'supplierId'],
            'active' => ['active'],
            'valuationMethod' => ['valuation_method', 'valuationMethod'],
            'tracking' => ['tracking'],
            'hasVariants' => ['has_variants', 'hasVariants'],
            'variantAttributes' => ['variant_attributes', 'variantAttributes'],
        ];
    }

    /** @return array<string, mixed> */
    private function productFromEntity(Product $p): array
    {
        return [
            'sku' => $p->sku, 'name' => $p->name, 'description' => $p->description ?? '', 'category' => $p->category ?? '',
            'type' => $p->type, 'unit' => $p->unit, 'barcode' => $p->barcode ?? '',
            'purchaseCost' => (float) $p->purchaseCost, 'salePrice' => (float) $p->salePrice,
            'taxRate' => (float) $p->taxRate, 'minStock' => (float) $p->minStock, 'supplierId' => $p->supplierId,
            'active' => $p->active, 'valuationMethod' => $p->valuationMethod, 'tracking' => $p->tracking,
            'hasVariants' => $p->hasVariants, 'variantAttributes' => $p->variantAttributes ?? [],
        ];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function normalizeProduct(array $data): array
    {
        $supplier = $data['supplierId'] ?? null;
        if ($supplier === '' || $supplier === 0 || $supplier === '0') {
            $supplier = null;
        }
        $attrs = $data['variantAttributes'] ?? [];
        if (is_string($attrs)) {
            $attrs = preg_split('/[\r\n,;]+/', $attrs) ?: [];
        }
        $attrList = [];
        foreach ((array) $attrs as $attr) {
            $attr = trim((string) $attr);
            if ($attr !== '') {
                $attrList[] = $attr;
            }
        }

        return [
            'sku' => trim((string) ($data['sku'] ?? '')),
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')),
            'category' => trim((string) ($data['category'] ?? '')),
            'type' => trim((string) ($data['type'] ?? 'stockable')),
            'unit' => trim((string) ($data['unit'] ?? 'u')),
            'barcode' => trim((string) ($data['barcode'] ?? '')),
            'purchaseCost' => $this->number($data['purchaseCost'] ?? 0, 'Le prix d’achat'),
            'salePrice' => $this->number($data['salePrice'] ?? 0, 'Le prix de vente'),
            'taxRate' => $this->number($data['taxRate'] ?? 0, 'Le taux de TVA'),
            'minStock' => $this->number($data['minStock'] ?? 0, 'Le seuil minimum'),
            'supplierId' => $supplier !== null ? (int) $supplier : null,
            'active' => $this->boolValue($data['active'] ?? true, true),
            'valuationMethod' => trim((string) ($data['valuationMethod'] ?? 'standard')),
            'tracking' => trim((string) ($data['tracking'] ?? 'none')),
            'hasVariants' => $this->boolValue($data['hasVariants'] ?? false),
            'variantAttributes' => $attrList ?: null,
        ];
    }

    /** @param array<string, mixed> $data */
    private function validateProduct(array $data, Company $company, ?Product $existing): void
    {
        if ($data['sku'] === '') {
            throw new \DomainException('Le code article (sku) est obligatoire.');
        }
        if (!preg_match('/^[A-Za-z0-9\-_.]+$/', $data['sku'])) {
            throw new \DomainException('Le code article ne peut contenir que lettres, chiffres, tirets, points et underscores.');
        }
        $dup = $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => $data['sku']]);
        if ($dup && $dup->id !== $existing?->id) {
            throw new \DomainException('Ce code article existe déjà dans le catalogue de la société.');
        }
        if ($data['name'] === '') {
            throw new \DomainException('La désignation (name) est obligatoire.');
        }
        if (!isset(Product::TYPES[$data['type']])) {
            throw new \DomainException('Type d’article invalide (stockable ou service).');
        }
        if ($data['unit'] === '') {
            throw new \DomainException('L’unité (unit) est obligatoire.');
        }
        if ($data['purchaseCost'] < 0) {
            throw new \DomainException('Le prix d’achat doit être positif ou nul.');
        }
        if ($data['salePrice'] < 0) {
            throw new \DomainException('Le prix de vente doit être positif ou nul.');
        }
        if ($data['taxRate'] < 0 || $data['taxRate'] > 100) {
            throw new \DomainException('Le taux de TVA doit être compris entre 0 et 100 %.');
        }
        if ($data['minStock'] < 0) {
            throw new \DomainException('Le seuil minimum doit être positif ou nul.');
        }
        if ($data['supplierId'] !== null) {
            $supplier = $this->em->getRepository(ThirdParty::class)->find($data['supplierId']);
            if (!$supplier || $supplier->company?->id !== $company->id || $supplier->type !== 'supplier') {
                throw new \DomainException('Fournisseur (supplier_id) invalide.');
            }
        }
        if (!isset(Product::VALUATION_METHODS[$data['valuationMethod']])) {
            throw new \DomainException('Méthode de valorisation invalide (standard, fifo ou cump).');
        }
        if (!isset(Product::TRACKING_MODES[$data['tracking']])) {
            throw new \DomainException('Mode de suivi invalide (none, lot ou serial).');
        }
    }

    /** @param array<string, mixed> $data */
    private function fillProduct(Product $product, array $data): void
    {
        $product->sku = $data['sku'];
        $product->name = $data['name'];
        $product->description = $data['description'] !== '' ? $data['description'] : null;
        $product->category = $data['category'] !== '' ? $data['category'] : null;
        $product->type = $data['type'];
        $product->unit = $data['unit'];
        $product->barcode = $data['barcode'] !== '' ? $data['barcode'] : null;
        $product->purchaseCost = number_format((float) $data['purchaseCost'], 3, '.', '');
        $product->salePrice = number_format((float) $data['salePrice'], 3, '.', '');
        $product->taxRate = number_format((float) $data['taxRate'], 2, '.', '');
        $product->minStock = number_format((float) $data['minStock'], 3, '.', '');
        $product->supplierId = $data['supplierId'];
        $product->active = (bool) $data['active'];
        $product->valuationMethod = $data['valuationMethod'];
        $product->tracking = $data['tracking'];
        $product->hasVariants = (bool) $data['hasVariants'];
        $product->variantAttributes = $data['variantAttributes'] ?: null;
    }

    /** @return array<string, list<string>> */
    private function variantMap(): array
    {
        return [
            'sku' => ['sku'],
            'name' => ['name'],
            'attributes' => ['attributes'],
            'barcode' => ['barcode'],
            'salePrice' => ['sale_price', 'salePrice'],
            'purchaseCost' => ['purchase_cost', 'purchaseCost'],
            'active' => ['active'],
        ];
    }

    /** @return array<string, mixed> */
    private function variantFromEntity(ProductVariant $v): array
    {
        return [
            'sku' => $v->sku, 'name' => $v->name ?? '', 'attributes' => $v->attributes ?? [],
            'barcode' => $v->barcode ?? '', 'salePrice' => $v->salePrice, 'purchaseCost' => $v->purchaseCost,
            'active' => $v->active,
        ];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function normalizeVariant(array $data): array
    {
        return [
            'sku' => trim((string) ($data['sku'] ?? '')),
            'name' => trim((string) ($data['name'] ?? '')),
            'attributes' => $this->parseAttributes($data['attributes'] ?? null),
            'barcode' => trim((string) ($data['barcode'] ?? '')),
            'salePrice' => $this->optionalNumber($data['salePrice'] ?? null, 'Le prix de vente de la variante'),
            'purchaseCost' => $this->optionalNumber($data['purchaseCost'] ?? null, 'Le coût d’achat de la variante'),
            'active' => $this->boolValue($data['active'] ?? true, true),
        ];
    }

    /** @param array<string, mixed> $data */
    private function validateVariant(array $data, Product $product, ?ProductVariant $existing): void
    {
        if ($data['sku'] === '') {
            throw new \DomainException('Le code (sku) de la variante est obligatoire.');
        }
        $dup = $this->em->getRepository(ProductVariant::class)->findOneBy(['product' => $product, 'sku' => $data['sku']]);
        if ($dup && $dup->id !== $existing?->id) {
            throw new \DomainException('Ce code variante existe déjà pour cet article.');
        }
        if ($data['salePrice'] !== null && $data['salePrice'] < 0) {
            throw new \DomainException('Le prix de vente de la variante doit être positif ou nul.');
        }
        if ($data['purchaseCost'] !== null && $data['purchaseCost'] < 0) {
            throw new \DomainException('Le coût d’achat de la variante doit être positif ou nul.');
        }
    }

    /** @param array<string, mixed> $data */
    private function fillVariant(ProductVariant $variant, array $data): void
    {
        $variant->sku = $data['sku'];
        $variant->name = $data['name'] !== '' ? $data['name'] : null;
        $variant->attributes = $data['attributes'];
        $variant->barcode = $data['barcode'] !== '' ? $data['barcode'] : null;
        $variant->salePrice = $data['salePrice'] !== null ? number_format((float) $data['salePrice'], 3, '.', '') : null;
        $variant->purchaseCost = $data['purchaseCost'] !== null ? number_format((float) $data['purchaseCost'], 3, '.', '') : null;
        $variant->active = (bool) $data['active'];
    }
}
