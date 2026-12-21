<?php

namespace App\Controller;

use App\Entity\Company;
use App\Entity\PriceRule;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\ThirdParty;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\PriceResolver;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class ProductController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly StockService $stock,
        private readonly PriceResolver $priceResolver,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/produits', name: 'app_products', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('product.view');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('category', ''));
        $type = (string) $request->query->get('type', '');
        $onlyLow = $request->query->getBoolean('low');
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 10;

        $base = $this->em->createQueryBuilder()->from(Product::class, 'p')->andWhere('p.company = :company')->setParameter('company', $company);
        $categories = [];
        foreach ((clone $base)->select('p.category')->distinct()->getQuery()->getResult() as $row) {
            if ($row['category']) {
                $categories[] = $row['category'];
            }
        }
        sort($categories);

        $qb = clone $base;
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(p.barcode, \'\')) LIKE :q OR LOWER(COALESCE(p.category, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if ($category !== '') {
            $qb->andWhere('p.category = :category')->setParameter('category', $category);
        }
        if (in_array($type, ['stockable', 'service'], true)) {
            $qb->andWhere('p.type = :type')->setParameter('type', $type);
        }

        $all = $qb->select('p')->orderBy('p.name', 'ASC')->getQuery()->getResult();
        $rows = [];
        $lowCount = 0;
        $stockValue = 0.0;
        foreach ($all as $product) {
            $info = $this->stockInfo($product);
            if ($info['low']) {
                $lowCount++;
            }
            $stockValue += $info['value'];
            if ($onlyLow && !$info['low']) {
                continue;
            }
            $rows[] = ['product' => $product, 'stock' => $info];
        }
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $totalProducts = (int) (clone $base)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
        $serviceCount = (int) (clone $base)->select('COUNT(p.id)')->andWhere('p.type = :t')->setParameter('t', 'service')->getQuery()->getSingleScalarResult();

        return $this->renderPage('product/index.html.twig', [
            'rows' => $rows,
            'categories' => $categories,
            'q' => $q,
            'category' => $category,
            'type' => $type,
            'onlyLow' => $onlyLow,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'kpis' => [
                'products' => $totalProducts,
                'services' => $serviceCount,
                'low' => $lowCount,
                'stock_value' => $stockValue,
            ],
        ], 'products');
    }

    #[Route('/produits/nouveau', name: 'app_product_new', methods: ['GET', 'POST'])]
    #[Route('/produits/{id}/modifier', name: 'app_product_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function form(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('product.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $product = null;
        if ($id) {
            $product = $this->em->getRepository(Product::class)->find($id);
            if (!$product || $product->company?->id !== $company->id) {
                throw new NotFoundHttpException('Article introuvable.');
            }
        }
        $isNew = $product === null;
        if ($isNew) {
            $product = new Product();
            $product->company = $company;
            $product->taxRate = $company->defaultTaxRate;
            $product->type = 'stockable';
            $product->unit = 'u';
            $product->valuationMethod = $company->defaultValuationMethod;
            $product->active = true;
        }
        $form = $this->formFromEntity($product);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = $this->formFromRequest($request);
            $errors = $this->validate($form, $company, $product);
            if (!$errors) {
                $this->hydrate($product, $form, $company);
                $this->em->persist($product);
                $this->em->flush();
                $this->audit->log($isNew ? 'create' : 'update', 'product', $product->id, sprintf('%s de l’article %s — %s', $isNew ? 'Création' : 'Modification', $product->sku, $product->name), [
                    'salePrice' => $product->salePrice,
                    'purchaseCost' => $product->purchaseCost,
                ]);
                $this->addFlash('success', $isNew ? sprintf('L’article « %s » a été créé.', $product->name) : sprintf('L’article « %s » a été mis à jour.', $product->name));

                return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
            }
        }
        $suppliers = $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'supplier', 'status' => 'active'], ['name' => 'ASC']);

        return $this->renderPage('product/form.html.twig', [
            'product' => $product,
            'isNew' => $isNew,
            'form' => $form,
            'errors' => $errors,
            'suppliers' => $suppliers,
        ], 'products');
    }

    #[Route('/produits/{id}/composants', name: 'app_product_components', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function components(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $repo = $this->em->getRepository(Product::class);
        $kit = $repo->find($id);
        if (!$kit || $kit->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $comp = $repo->find((int) $request->request->get('component_id', 0));
        if ($request->request->get('op') === 'remove') {
            foreach ($kit->components as $c) {
                if ($c->component?->id === $comp?->id) {
                    $kit->components->removeElement($c);
                }
            }
            $this->em->flush();
        } elseif ($kit->isStockable()) {
            $this->addFlash('error', 'Un kit doit être un article non stockable (type « Service / prestation ») : seuls ses composants sont stockés.');
        } elseif (!$comp || $comp->company?->id !== $kit->company?->id || !$comp->isStockable() || $comp->id === $kit->id) {
            $this->addFlash('error', 'Le composant doit être un article stockable.');
        } else {
            $q = (float) str_replace(',', '.', (string) $request->request->get('quantity', '1'));
            if ($q <= 0) {
                $this->addFlash('error', 'Quantité invalide.');
            } else {
                $existing = null;
                foreach ($kit->components as $c) {
                    if ($c->component?->id === $comp->id) {
                        $existing = $c;
                    }
                }
                $existing ??= new \App\Entity\ProductComponent();
                $existing->kit = $kit;
                $existing->component = $comp;
                $existing->quantity = number_format($q, 3, '.', '');
                if (!$existing->id) {
                    $kit->components->add($existing);
                }
                $this->em->flush();
                $this->addFlash('success', 'Composant enregistré.');
            }
        }

        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    #[Route('/produits/{id}/codes-barres', name: 'app_product_barcodes', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function barcodes(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $repo = $this->em->getRepository(\App\Entity\ProductBarcode::class);
        if ($request->request->get('op') === 'remove') {
            $b = $repo->findOneBy(['id' => (int) $request->request->get('barcode_id'), 'product' => $product]);
            if ($b) {
                $product->barcodes->removeElement($b);
                $this->em->flush();
            }
        } else {
            $code = mb_substr(trim((string) $request->request->get('code', '')), 0, 64);
            $units = (float) str_replace(',', '.', (string) $request->request->get('units', '1'));
            if ($code === '' || $units <= 0) {
                $this->addFlash('error', 'Code et quantité par conditionnement obligatoires.');
            } elseif ($repo->findOneBy(['company' => $company, 'code' => $code]) || $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'barcode' => $code])) {
                $this->addFlash('error', 'Ce code-barres est déjà utilisé.');
            } else {
                $b = new \App\Entity\ProductBarcode();
                $b->company = $company;
                $b->product = $product;
                $b->code = $code;
                $b->packaging = mb_substr(trim((string) $request->request->get('packaging', '')), 0, 80) ?: null;
                $b->unitsPerPack = number_format($units, 3, '.', '');
                $product->barcodes->add($b);
                $this->em->flush();
                $this->addFlash('success', 'Code-barres ajouté.');
            }
        }

        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    #[Route('/produits/{id}/traductions', name: 'app_product_translations', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function translations(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $locale = strtolower(trim((string) $request->request->get('locale', '')));
        $existing = null;
        foreach ($product->translations as $t) {
            if ($t->locale === $locale) {
                $existing = $t;
            }
        }
        if ($request->request->get('op') === 'remove') {
            if ($existing) {
                $product->translations->removeElement($existing);
                $this->em->flush();
            }
        } else {
            $name = mb_substr(trim((string) $request->request->get('name', '')), 0, 180);
            if (!preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $locale) || $name === '') {
                $this->addFlash('error', 'Langue (ex. en, ar) et désignation obligatoires.');
            } else {
                $existing ??= new \App\Entity\ProductTranslation();
                $existing->product = $product;
                $existing->locale = $locale;
                $existing->name = $name;
                $existing->description = trim((string) $request->request->get('description', '')) ?: null;
                if (!$existing->id) {
                    $product->translations->add($existing);
                }
                $this->em->flush();
                $this->addFlash('success', 'Désignation enregistrée.');
            }
        }

        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    #[Route('/produits/{id}/equivalents', name: 'app_product_equivalents', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function equivalents(Request $request, int $id): Response
    {
        $this->denyPerm('product.manage');
        $this->checkCsrf($request);
        $repo = $this->em->getRepository(Product::class);
        $product = $repo->find($id);
        if (!$product || $product->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $other = $repo->find((int) $request->request->get('other_id', 0));
        if (!$other || $other->company?->id !== $this->company()->id || $other->id === $product->id) {
            $this->addFlash('error', 'Article équivalent invalide.');
        } elseif ($request->request->get('op') === 'remove') {
            $product->removeEquivalent($other);
            $this->em->flush();
            $this->addFlash('success', 'Équivalence retirée.');
        } else {
            $product->addEquivalent($other);
            $this->em->flush();
            $this->addFlash('success', sprintf('« %s » ajouté comme équivalent.', $other->name));
        }

        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    #[Route('/produits/{id}', name: 'app_product_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('product.view');
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['id' => 'ASC']);
        $levels = [];
        foreach ($warehouses as $warehouse) {
            $level = $this->stock->getLevel($product, $warehouse);
            $levels[] = [
                'warehouse' => $warehouse,
                'physical' => $level ? $level->getQuantityFloat() : 0.0,
                'reserved' => $level ? $level->getReservedFloat() : 0.0,
                'available' => $level ? $level->getAvailable() : 0.0,
            ];
        }
        $movements = [];
        if ($this->permissions->can($this->currentUser(), 'stock.view')) {
            $movements = $this->em->getRepository(StockMovement::class)->findBy(['product' => $product], ['createdAt' => 'DESC', 'id' => 'DESC'], 12);
        }
        $rules = $this->em->createQueryBuilder()->select('r')->from(PriceRule::class, 'r')
            ->andWhere('r.company = :company')->andWhere('r.active = true')
            ->andWhere('r.product = :product OR (r.product IS NULL AND r.category = :category)')
            ->setParameter('company', $company)->setParameter('product', $product)->setParameter('category', $product->category ?? '__none__')
            ->orderBy('r.discountPercent', 'DESC')->getQuery()->getResult();
        $variants = $this->em->getRepository(ProductVariant::class)->findBy(['product' => $product], ['id' => 'ASC']);
        $lots = $product->usesLots()
            ? $this->em->createQueryBuilder()->select('l', 'w', 'v')->from(StockLot::class, 'l')
                ->join('l.warehouse', 'w')->leftJoin('l.variant', 'v')
                ->andWhere('l.product = :product')->andWhere('l.company = :company')->andWhere('l.quantity > 0')
                ->setParameter('product', $product)->setParameter('company', $company)
                ->orderBy('CASE WHEN l.expiryDate IS NULL THEN 1 ELSE 0 END', 'ASC')->addOrderBy('l.expiryDate', 'ASC')
                ->getQuery()->getResult()
            : [];

        return $this->renderPage('product/show.html.twig', [
            'product' => $product,
            'stock' => $this->stockInfo($product),
            'levels' => $levels,
            'movements' => $movements,
            'rules' => $rules,
            'variants' => $variants,
            'kitAvailable' => $product->isKit() ? $this->kitAvailable($product) : null,
            'otherProducts' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'lots' => $lots,
            'resolved' => $this->priceResolver->resolve($product),
            'supplier' => $product->supplierId ? $this->em->getRepository(ThirdParty::class)->find($product->supplierId) : null,
            'canManage' => $this->permissions->can($this->currentUser(), 'product.manage'),
            'valuationMethods' => Product::VALUATION_METHODS,
            'trackingModes' => Product::TRACKING_MODES,
        ], 'products');
    }

    #[Route('/produits/{id}/variantes', name: 'app_product_variant_new', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[Route('/produits/{id}/variantes/{variant}', name: 'app_product_variant_edit', methods: ['POST'], requirements: ['id' => '\d+', 'variant' => '\d+'])]
    public function variantSave(int $id, Request $request, ?int $variant = null): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('product.manage');
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product || $product->company?->id !== $company->id) {
            throw new NotFoundHttpException('Article introuvable.');
        }
        $entity = null;
        if ($variant !== null) {
            $entity = $this->em->getRepository(ProductVariant::class)->find($variant);
            if (!$entity || $entity->product?->id !== $product->id) {
                throw new NotFoundHttpException('Variante introuvable.');
            }
        }
        $sku = trim((string) $request->request->get('sku', ''));
        $name = trim((string) $request->request->get('name', ''));
        $attributesRaw = trim((string) $request->request->get('attributes', ''));
        $saleRaw = trim((string) $request->request->get('sale_price', ''));
        $costRaw = trim((string) $request->request->get('purchase_cost', ''));
        $barcode = trim((string) $request->request->get('barcode', ''));
        $active = $request->request->has('active') ? $request->request->getBoolean('active') : true;
        $errors = [];
        if ($sku === '') {
            $errors[] = 'Le code (SKU) de la variante est obligatoire.';
        } else {
            $existing = $this->em->getRepository(ProductVariant::class)->findOneBy(['product' => $product, 'sku' => $sku]);
            if ($existing && $existing->id !== $entity?->id) {
                $errors[] = 'Ce code variante existe déjà pour cet article.';
            }
        }
        if ($saleRaw !== '' && (!is_numeric(str_replace(',', '.', $saleRaw)) || (float) str_replace(',', '.', $saleRaw) < 0)) {
            $errors[] = 'Le prix de vente de la variante est invalide.';
        }
        if ($costRaw !== '' && (!is_numeric(str_replace(',', '.', $costRaw)) || (float) str_replace(',', '.', $costRaw) < 0)) {
            $errors[] = 'Le coût d’achat de la variante est invalide.';
        }
        if ($errors) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
        }
        $isNew = $entity === null;
        if (!$entity) {
            $entity = new ProductVariant();
            $entity->company = $company;
            $entity->product = $product;
            $entity->createdAt = new \DateTimeImmutable();
            $this->em->persist($entity);
        }
        $entity->sku = $sku;
        $entity->name = $name !== '' ? $name : null;
        $entity->attributes = $this->parseAttributes($attributesRaw);
        $entity->barcode = $barcode !== '' ? $barcode : null;
        $entity->salePrice = $saleRaw !== '' ? number_format((float) str_replace(',', '.', $saleRaw), 3, '.', '') : null;
        $entity->purchaseCost = $costRaw !== '' ? number_format((float) str_replace(',', '.', $costRaw), 3, '.', '') : null;
        $entity->active = $active;
        if (!$product->hasVariants) {
            $product->hasVariants = true;
        }
        $this->em->flush();
        $this->audit->log($isNew ? 'create' : 'update', 'product_variant', $entity->id, sprintf('%s variante %s de %s', $isNew ? 'Création' : 'Modification', $entity->sku, $product->name), [
            'product' => $product->sku,
            'attributes' => $entity->attributes,
            'sale_price' => $entity->salePrice,
        ]);
        $this->addFlash('success', sprintf('Variante %s enregistrée pour « %s ».', $entity->sku, $product->name));

        return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
    }

    #[Route('/produits/{id}/variantes/{variant}/supprimer', name: 'app_product_variant_delete', methods: ['POST'], requirements: ['id' => '\d+', 'variant' => '\d+'])]
    public function variantDelete(int $id, int $variant, Request $request): Response
    {
        $this->checkCsrf($request);
        $this->denyPerm('product.manage');
        $company = $this->company();
        $product = $this->em->getRepository(Product::class)->find($id);
        $entity = $this->em->getRepository(ProductVariant::class)->find($variant);
        if (!$product || !$entity || $product->company?->id !== $company->id || $entity->product?->id !== $product->id) {
            throw new NotFoundHttpException('Variante introuvable.');
        }
        $levels = $this->em->getRepository(StockLevel::class)->findBy(['variant' => $entity]);
        foreach ($levels as $level) {
            if ($level->getQuantityFloat() > 0.0005 || $level->getReservedFloat() > 0.0005) {
                $this->addFlash('error', 'Impossible de supprimer une variante encore en stock ou réservée.');

                return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
            }
        }
        $sku = $entity->sku;
        $this->em->remove($entity);
        $this->em->flush();
        $this->audit->log('delete', 'product_variant', $variant, sprintf('Suppression de la variante %s de %s', $sku, $product->name));
        $this->addFlash('success', sprintf('Variante %s supprimée.', $sku));

        return $this->redirectToRoute('app_product_show', ['id' => $product->id]);
    }

    /** @return array<string, string>|null */
    private function parseAttributes(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }
        $result = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([^:=]+)[:=](.+)$/u', $part, $m)) {
                $result[trim($m[1])] = trim($m[2]);
            } else {
                $result[] = $part;
            }
        }

        return $result ?: null;
    }

    private function stockInfo(Product $product): array
    {
        $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
        $physical = 0.0;
        $reserved = 0.0;
        foreach ($levels as $level) {
            $physical += $level->getQuantityFloat();
            $reserved += $level->getReservedFloat();
        }
        $available = round($physical - $reserved, 3);
        $low = $product->isStockable() && $available <= (float) $product->minStock;

        return [
            'physical' => round($physical, 3),
            'reserved' => round($reserved, 3),
            'available' => $available,
            'low' => $low,
            'value' => round($physical * ($product->valuationMethod !== 'standard' ? $product->getValuationCost() : (float) $product->purchaseCost), 2),
        ];
    }

    private function formFromEntity(Product $p): array
    {
        return [
            'sku' => $p->sku,
            'name' => $p->name,
            'category' => $p->category ?? '',
            'type' => $p->type,
            'unit' => $p->unit,
            'barcode' => $p->barcode ?? '',
            'brandId' => $p->brand?->id,
            'purchaseCost' => $p->purchaseCost,
            'salePrice' => $p->salePrice,
            'taxRate' => $p->taxRate,
            'minStock' => $p->minStock,
            'maxStock' => $p->maxStock,
            'orderMultiple' => $p->orderMultiple,
            'leadTimeDays' => (string) $p->leadTimeDays,
            'supplierId' => $p->supplierId,
            'active' => $p->active,
            'description' => $p->description ?? '',
            'valuationMethod' => $p->valuationMethod,
            'tracking' => $p->tracking,
            'hasVariants' => $p->hasVariants,
            'variantAttributes' => implode(', ', array_map(
                fn ($k, $v) => is_string($k) ? $k.'='.$v : (string) $v,
                array_keys((array) ($p->variantAttributes ?? [])),
                array_values((array) ($p->variantAttributes ?? []))
            )),
        ];
    }

    private function formFromRequest(Request $request): array
    {
        return [
            'sku' => trim((string) $request->request->get('sku', '')),
            'name' => trim((string) $request->request->get('name', '')),
            'category' => trim((string) $request->request->get('category', '')),
            'type' => (string) $request->request->get('type', 'stockable'),
            'unit' => trim((string) $request->request->get('unit', 'u')),
            'barcode' => trim((string) $request->request->get('barcode', '')),
            'brandId' => (int) $request->request->get('brandId', 0) ?: null,
            'purchaseCost' => trim((string) $request->request->get('purchaseCost', '0')),
            'salePrice' => trim((string) $request->request->get('salePrice', '0')),
            'taxRate' => trim((string) $request->request->get('taxRate', '20')),
            'minStock' => trim((string) $request->request->get('minStock', '0')),
            'maxStock' => trim((string) $request->request->get('maxStock', '0')) ?: '0',
            'orderMultiple' => trim((string) $request->request->get('orderMultiple', '0')) ?: '0',
            'leadTimeDays' => trim((string) $request->request->get('leadTimeDays', '0')) ?: '0',
            'supplierId' => $request->request->get('supplierId') ?: null,
            'active' => $request->request->getBoolean('active'),
            'description' => trim((string) $request->request->get('description', '')),
            'valuationMethod' => (string) $request->request->get('valuationMethod', 'standard'),
            'tracking' => (string) $request->request->get('tracking', 'none'),
            'hasVariants' => $request->request->getBoolean('hasVariants'),
            'variantAttributes' => trim((string) $request->request->get('variantAttributes', '')),
        ];
    }

    /** @return array<string, string> */
    private function validate(array $form, Company $company, Product $product): array
    {
        $errors = [];
        if ($form['sku'] === '') {
            $errors['sku'] = 'Le code article est obligatoire.';
        } elseif (!preg_match('/^[A-Za-z0-9\-_.]+$/', $form['sku'])) {
            $errors['sku'] = 'Le code article ne peut contenir que lettres, chiffres, tirets, points et underscores.';
        } else {
            $existing = $this->em->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => $form['sku']]);
            if ($existing && $existing->id !== $product->id) {
                $errors['sku'] = 'Ce code article existe déjà dans le catalogue.';
            }
        }
        if ($form['name'] === '') {
            $errors['name'] = 'La désignation est obligatoire.';
        }
        if (!isset(Product::TYPES[$form['type']])) {
            $errors['type'] = 'Type d’article invalide.';
        }
        if ($form['unit'] === '') {
            $errors['unit'] = 'L’unité est obligatoire.';
        }
        foreach (['purchaseCost' => 'Le prix d’achat', 'salePrice' => 'Le prix de vente'] as $key => $label) {
            if (!is_numeric($form[$key]) || (float) $form[$key] < 0) {
                $errors[$key] = $label.' doit être un nombre positif.';
            }
        }
        if (!is_numeric($form['taxRate']) || (float) $form['taxRate'] < 0 || (float) $form['taxRate'] > 100) {
            $errors['taxRate'] = 'Le taux de TVA doit être compris entre 0 et 100 %.';
        }
        if (!is_numeric($form['minStock']) || (float) $form['minStock'] < 0) {
            $errors['minStock'] = 'Le seuil minimum doit être un nombre positif.';
        }
        foreach (['maxStock' => 'Le stock cible', 'orderMultiple' => 'Le multiple de commande'] as $k => $label) {
            if (!is_numeric($form[$k]) || (float) $form[$k] < 0) {
                $errors[$k] = $label.' doit être un nombre positif.';
            }
        }
        if (!ctype_digit((string) $form['leadTimeDays']) || (int) $form['leadTimeDays'] > 365) {
            $errors['leadTimeDays'] = 'Le délai doit être un nombre de jours entre 0 et 365.';
        }
        if (!isset($errors['maxStock']) && (float) $form['maxStock'] > 0 && (float) $form['maxStock'] < (float) $form['minStock']) {
            $errors['maxStock'] = 'Le stock cible doit être supérieur ou égal au stock minimum.';
        }
        if ($form['supplierId']) {
            $supplier = $this->em->getRepository(ThirdParty::class)->find((int) $form['supplierId']);
            if (!$supplier || $supplier->company?->id !== $company->id || $supplier->type !== 'supplier') {
                $errors['supplierId'] = 'Fournisseur invalide.';
            }
        }
        if (!isset(Product::VALUATION_METHODS[$form['valuationMethod']])) {
            $errors['valuationMethod'] = 'Méthode de valorisation invalide.';
        }
        if (!isset(Product::TRACKING_MODES[$form['tracking']])) {
            $errors['tracking'] = 'Mode de suivi invalide.';
        }

        return $errors;
    }

    private function hydrate(Product $product, array $form, Company $company): void
    {
        $product->sku = $form['sku'];
        $product->name = $form['name'];
        $product->category = $form['category'] ?: null;
        $product->type = $form['type'];
        $product->unit = $form['unit'];
        $product->barcode = $form['barcode'] ?: null;
        $brand = $form['brandId'] ? $this->em->getRepository(\App\Entity\Brand::class)->findOneBy(['id' => $form['brandId'], 'company' => $company]) : null;
        $product->brand = $brand;
        $product->purchaseCost = number_format((float) $form['purchaseCost'], 3, '.', '');
        $product->salePrice = number_format((float) $form['salePrice'], 3, '.', '');
        $product->taxRate = number_format((float) $form['taxRate'], 2, '.', '');
        $product->minStock = number_format((float) $form['minStock'], 3, '.', '');
        $product->maxStock = number_format((float) $form['maxStock'], 3, '.', '');
        $product->orderMultiple = number_format((float) $form['orderMultiple'], 3, '.', '');
        $product->leadTimeDays = (int) $form['leadTimeDays'];
        $product->supplierId = $form['supplierId'] ? (int) $form['supplierId'] : null;
        $product->active = (bool) $form['active'];
        $product->description = $form['description'] ?: null;
        $product->valuationMethod = $form['valuationMethod'];
        $product->tracking = $form['tracking'];
        $product->hasVariants = (bool) $form['hasVariants'];
        $product->variantAttributes = $form['variantAttributes'] !== '' ? $this->parseAttributes($form['variantAttributes']) : null;
    }

    /** Nombre de kits constituables avec le stock disponible (tous dépôts). */
    private function kitAvailable(Product $kit): int
    {
        $min = null;
        foreach ($kit->components as $c) {
            $n = (int) floor($this->stock->getTotalAvailable($c->component) / max(0.001, (float) $c->quantity));
            $min = $min === null ? $n : min($min, $n);
        }

        return max(0, (int) $min);
    }
}
