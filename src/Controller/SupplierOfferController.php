<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\SupplierOffer;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\SupplierOfferService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Offres fournisseurs et comparatif. */
class SupplierOfferController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly SupplierOfferService $offers,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/achats/offres', name: 'app_supplier_offers', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('purchase.view');
        $company = $this->company();
        $canManage = $this->permissions->can($this->currentUser(), 'purchase.manage');
        if ($request->isMethod('POST')) {
            $this->denyPerm('purchase.manage');
            $this->checkCsrf($request);
            $b = $request->request;
            try {
                if ($b->get('delete')) {
                    $o = $this->em->getRepository(SupplierOffer::class)->findOneBy(['id' => (int) $b->get('delete'), 'company' => $company]);
                    if ($o) {
                        $this->em->remove($o);
                        $this->em->flush();
                    }
                } else {
                    $product = $this->em->getRepository(Product::class)->find((int) $b->get('product_id'));
                    $supplier = $this->em->getRepository(ThirdParty::class)->find((int) $b->get('supplier_id'));
                    $price = (float) str_replace(',', '.', (string) $b->get('unit_price'));
                    if (!$product || $product->company?->id !== $company->id || !$supplier || $supplier->company?->id !== $company->id || !$supplier->isSupplier() || $price <= 0) {
                        throw new \DomainException('Article, fournisseur et prix positif obligatoires.');
                    }
                    $validRaw = trim((string) $b->get('valid_until'));
                    $valid = $validRaw !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $validRaw) ?: throw new \DomainException('Date de validité invalide.')) : null;
                    $o = new SupplierOffer();
                    $o->company = $company;
                    $o->product = $product;
                    $o->supplier = $supplier;
                    $o->unitPrice = number_format($price, 3, '.', '');
                    $o->minQuantity = number_format(max(0.001, (float) str_replace(',', '.', (string) ($b->get('min_quantity') ?: '1'))), 3, '.', '');
                    $o->leadTimeDays = max(0, (int) $b->get('lead_time'));
                    $o->validUntil = $valid;
                    $o->reference = trim((string) $b->get('reference')) ?: null;
                    $o->notes = trim((string) $b->get('notes')) ?: null;
                    $o->createdBy = $this->currentUser();
                    $this->em->persist($o);
                    $this->em->flush();
                    $this->addFlash('success', 'Offre enregistrée.');
                }
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_supplier_offers', ['product' => (int) $b->get('product_id') ?: null]);
        }
        $productId = $this->inputInt($request, 'product', 0);
        $qty = max(0.001, (float) str_replace(',', '.', (string) $request->query->get('qty', '1')));
        $product = $productId ? $this->em->getRepository(Product::class)->find($productId) : null;
        if ($product && $product->company?->id !== $company->id) {
            $product = null;
        }
        $all = $this->em->getRepository(SupplierOffer::class)->findBy($product ? ['company' => $company, 'product' => $product] : ['company' => $company], ['id' => 'DESC'], 300);

        return $this->renderPage('supplier_offer/index.html.twig', [
            'product' => $product, 'qty' => $qty, 'offers' => $all, 'ranked' => $product ? $this->offers->ranked($product, $qty) : [],
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'suppliers' => $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'type' => 'supplier'], ['name' => 'ASC']),
            'canManage' => $canManage,
        ], 'purchase_offers');
    }
}
