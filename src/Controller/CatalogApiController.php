<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\ThirdParty;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AuditService;
use App\Service\InvoiceService;
use App\Service\PermissionService;
use App\Service\PriceResolver;
use App\Service\SearchService;
use App\Service\StockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class CatalogApiController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PriceResolver $priceResolver,
        private readonly StockService $stock,
        private readonly InvoiceService $invoices,
        private readonly SearchService $searchService,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/api/catalog/products', name: 'api_catalog_products', methods: ['GET'])]
    public function products(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'product.view')) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $thirdParty = null;
        if ($this->inputInt($request, 'third_party_id')) {
            $thirdParty = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party_id'));
            if (!$thirdParty || $thirdParty->company?->id !== $company->id) {
                $thirdParty = null;
            }
        }
        $warehouse = null;
        if ($this->inputInt($request, 'warehouse_id')) {
            $warehouse = $this->em->getRepository(Warehouse::class)->find($this->inputInt($request, 'warehouse_id'));
            if (!$warehouse || $warehouse->company?->id !== $company->id) {
                $warehouse = null;
            }
        }
        $limit = min(200, max(1, $this->inputInt($request, 'limit', 60)));

        $qb = $this->em->createQueryBuilder()->select('p')->from(Product::class, 'p')
            ->andWhere('p.company = :company')->andWhere('p.active = true')
            ->setParameter('company', $company)->orderBy('p.name', 'ASC')->setMaxResults($limit);
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(p.name) LIKE :q OR LOWER(p.sku) LIKE :q OR LOWER(COALESCE(p.category, \'\')) LIKE :q OR LOWER(COALESCE(p.barcode, \'\')) LIKE :q')
                ->setParameter('q', $term);
        }
        if (in_array($request->query->get('type'), ['stockable', 'service'], true)) {
            $qb->andWhere('p.type = :type')->setParameter('type', (string) $request->query->get('type'));
        }
        if ($request->query->get('category')) {
            $qb->andWhere('p.category = :category')->setParameter('category', (string) $request->query->get('category'));
        }

        $quantity = max(0.001, (float) str_replace(',', '.', (string) $request->query->get('quantity', '1')));
        $rows = [];
        /** @var Product $product */
        foreach ($qb->getQuery()->getResult() as $product) {
            $resolved = $this->priceResolver->resolve($product, $thirdParty, $quantity);
            $levels = $this->em->getRepository(StockLevel::class)->findBy(['product' => $product]);
            $physical = 0.0;
            $reserved = 0.0;
            $available = 0.0;
            foreach ($levels as $level) {
                if ($warehouse && $level->warehouse?->id !== $warehouse->id) {
                    continue;
                }
                $physical += $level->getQuantityFloat();
                $reserved += $level->getReservedFloat();
                $available += $level->getAvailable();
            }
            $rows[] = [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->category,
                'type' => $product->type,
                'unit' => $product->unit,
                'salePrice' => (float) $product->salePrice,
                'listPrice' => $resolved['listPrice'],
                'price' => $resolved['price'],
                'discountPercent' => $resolved['discountPercent'],
                'source' => $resolved['source'],
                'priceList' => $resolved['priceList'],
                'taxRate' => (float) $product->taxRate,
                'minStock' => (float) $product->minStock,
                'stock' => [
                    'physical' => round($physical, 3),
                    'reserved' => round($reserved, 3),
                    'available' => round($available, 3),
                    'low' => $product->isStockable() && round($available, 3) <= (float) $product->minStock,
                ],
            ];
        }

        return new JsonResponse(['products' => $rows, 'count' => count($rows)]);
    }

    #[Route('/api/catalog/third-party/{id}', name: 'api_catalog_third_party', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function thirdParty(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'thirdparty.view')) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        $company = $this->company();
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }
        if (!$this->access->canAccessThirdParty($user, $tp)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        $openInvoices = [];
        $outstanding = 0.0;
        if ($tp->isCustomer()) {
            foreach ($this->invoices->getOpenInvoices($tp) as $invoice) {
                $balance = $this->invoices->getBalance($invoice);
                $outstanding += $balance;
                $openInvoices[] = [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'issueDate' => $invoice->issueDate->format('Y-m-d'),
                    'dueDate' => $invoice->dueDate?->format('Y-m-d'),
                    'total' => (float) $invoice->total,
                    'balance' => $balance,
                    'daysOverdue' => $this->invoices->getDaysOverdue($invoice),
                    'status' => $invoice->status,
                    'statusLabel' => $invoice->getStatusLabel(),
                ];
            }
        }

        return new JsonResponse([
            'id' => $tp->id,
            'code' => $tp->code,
            'name' => $tp->name,
            'type' => $tp->type,
            'typeLabel' => $tp->getTypeLabel(),
            'status' => $tp->status,
            'statusLabel' => $tp->getStatusLabel(),
            'blocked' => in_array($tp->status, ['blocked', 'inactive'], true),
            'paymentTerms' => $tp->paymentTerms,
            'discountPercent' => (float) $tp->discountPercent,
            'creditLimit' => (float) $tp->creditLimit,
            'outstanding' => AmountService::roundForCompany($company, $outstanding),
            'city' => $tp->city,
            'address' => $tp->address,
            'email' => $tp->email,
            'openInvoices' => $openInvoices,
        ]);
    }

    #[Route('/api/catalog/third-party/{id}/open-invoices', name: 'api_catalog_open_invoices', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function openInvoices(int $id): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->permissions->can($user, 'finance.view')) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        $company = $this->company();
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $company->id) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }
        if (!$this->access->canAccessThirdParty($user, $tp)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }
        $rows = [];
        $total = 0.0;
        $deliveries = [];
        $deliveryTotal = 0.0;
        if ($tp->isCustomer()) {
            foreach ($this->invoices->getOpenInvoices($tp) as $invoice) {
                $balance = $this->invoices->getBalance($invoice);
                $total += $balance;
                $rows[] = [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'issueDate' => $invoice->issueDate->format('Y-m-d'),
                    'dueDate' => $invoice->dueDate?->format('Y-m-d'),
                    'total' => (float) $invoice->total,
                    'balance' => $balance,
                    'daysOverdue' => $this->invoices->getDaysOverdue($invoice),
                    'status' => $invoice->status,
                    'statusLabel' => $invoice->getStatusLabel(),
                ];
            }
            foreach ($this->invoices->getPayableDeliveries($tp) as $row) {
                if ($row['payable'] <= AmountService::tolerance($company)) {
                    continue;
                }
                $delivery = $row['delivery'];
                $deliveryTotal += $row['payable'];
                $deliveries[] = [
                    'id' => $delivery->id,
                    'number' => $delivery->number,
                    'issueDate' => $delivery->issueDate->format('Y-m-d'),
                    'deliveryDate' => $delivery->deliveryDate?->format('Y-m-d'),
                    'remaining' => $row['remaining'],
                    'paid' => $row['paid'],
                    'payable' => $row['payable'],
                ];
            }
        }

        return new JsonResponse([
            'third_party_id' => $tp->id,
            'name' => $tp->name,
            'invoices' => $rows,
            'total_balance' => AmountService::roundForCompany($company, $total),
            'deliveries' => $deliveries,
            'total_deliveries' => AmountService::roundForCompany($company, $deliveryTotal),
        ]);
    }

    #[Route('/api/quick-search', name: 'api_quick_search', methods: ['GET'])]
    public function quickSearch(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $q = trim((string) $request->query->get('q', ''));
        $items = [];
        if (mb_strlen($q) >= 2) {
            $result = $this->searchService->search($user, $q, 5);
            foreach ($result['thirdParties'] as $tp) {
                /** @var ThirdParty $tp */
                $items[] = [
                    'group' => 'Tiers',
                    'groupKey' => 'thirdParties',
                    'icon' => 'users',
                    'label' => $tp->name,
                    'meta' => $tp->code.' · '.$tp->getTypeLabel(),
                    'url' => '/tiers/'.$tp->id,
                ];
            }
            foreach ($result['products'] as $product) {
                /** @var Product $product */
                $items[] = [
                    'group' => 'Catalogue',
                    'groupKey' => 'products',
                    'icon' => 'package',
                    'label' => $product->name,
                    'meta' => $product->sku.' · '.number_format((float) $product->salePrice, 2, ',', ' ').' '.$this->companyContext->getCompany($user)?->currency,
                    'url' => '/produits/'.$product->id,
                ];
            }
            foreach ($result['documents'] as $doc) {
                /** @var CommercialDocument $doc */
                $items[] = [
                    'group' => 'Documents',
                    'groupKey' => 'documents',
                    'icon' => CommercialDocument::TYPE_ICONS[$doc->type] ?? 'file',
                    'label' => $doc->number.' — '.($doc->thirdParty?->name ?? ''),
                    'meta' => $doc->getTypeLabel().' · '.$doc->getStatusLabel(),
                    'url' => '/documents/'.$doc->id,
                ];
            }
            foreach ($result['opportunities'] as $opp) {
                $items[] = [
                    'group' => 'CRM',
                    'groupKey' => 'opportunities',
                    'icon' => 'target',
                    'label' => $opp->title,
                    'meta' => $opp->getStageLabel().' · '.number_format((float) $opp->amount, 2, ',', ' ').' '.$this->companyContext->getCompany($user)?->currency,
                    'url' => '/crm/opportunites/'.$opp->id,
                ];
            }
        }

        return new JsonResponse(['query' => $q, 'items' => $items, 'count' => count($items)]);
    }
}
