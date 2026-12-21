<?php

namespace App\Controller;

use App\Entity\PriceRule;
use App\Entity\Product;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Promotions avancées : remises de volume, remises panier, cumul / non-cumul. */
class PromotionController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/produits/promotions', name: 'app_promotions', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('product.view');
        $company = $this->company();
        $canManage = $this->permissions->can($this->currentUser(), 'product.manage');
        $repo = $this->em->getRepository(PriceRule::class);
        if ($request->isMethod('POST')) {
            $this->denyPerm('product.manage');
            $this->checkCsrf($request);
            $b = $request->request;
            try {
                if ($id = (int) $b->get('toggle')) {
                    $r = $repo->findOneBy(['id' => $id, 'company' => $company]);
                    if ($r) {
                        $r->active = !$r->active;
                        $this->em->flush();
                    }
                } elseif ($id = (int) $b->get('delete')) {
                    $r = $repo->findOneBy(['id' => $id, 'company' => $company]);
                    if ($r) {
                        $this->em->remove($r);
                        $this->em->flush();
                    }
                } else {
                    $f = static fn (mixed $v) => (float) str_replace([',', ' '], ['.', ''], (string) $v);
                    $kind = $b->get('kind') === 'basket' ? 'basket' : 'item';
                    $name = trim((string) $b->get('name'));
                    $pct = $f($b->get('discount'));
                    if ($name === '' || $pct <= 0 || $pct > 100) {
                        throw new \DomainException('Nom et remise (0–100 %) obligatoires.');
                    }
                    $r = new PriceRule();
                    $r->company = $company;
                    $r->kind = $kind;
                    $r->name = mb_substr($name, 0, 140);
                    $r->discountPercent = number_format($pct, 2, '.', '');
                    $r->stackable = $b->getBoolean('stackable');
                    if ($kind === 'basket') {
                        $min = $f($b->get('min_basket'));
                        if ($min <= 0) {
                            throw new \DomainException('Indiquez le montant minimal du panier.');
                        }
                        $r->minBasket = number_format($min, 2, '.', '');
                    } else {
                        $product = ($pid = (int) $b->get('product_id')) ? $this->em->getRepository(Product::class)->find($pid) : null;
                        $category = trim((string) $b->get('category')) ?: null;
                        if ((!$product || $product->company?->id !== $company->id) && !$category) {
                            throw new \DomainException('Ciblez un article ou une catégorie.');
                        }
                        $r->product = $product && $product->company?->id === $company->id ? $product : null;
                        $r->category = $r->product ? null : $category;
                        $r->minQuantity = number_format(max(1, $f($b->get('min_quantity') ?: 1)), 3, '.', '');
                    }
                    foreach (['start' => 'startDate', 'end' => 'endDate'] as $in => $prop) {
                        $raw = trim((string) $b->get($in));
                        if ($raw !== '') {
                            $r->$prop = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw) ?: throw new \DomainException('Date invalide.');
                        }
                    }
                    $this->em->persist($r);
                    $this->em->flush();
                    $this->audit->log('create', 'price_rule', $r->id, sprintf('Promotion « %s » (−%s %%, %s)', $r->name, $r->discountPercent, PriceRule::KINDS[$kind]));
                    $this->addFlash('success', 'Promotion créée.');
                }
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_promotions');
        }

        return $this->renderPage('product/promotions.html.twig', [
            'rules' => $repo->findBy(['company' => $company], ['id' => 'DESC']),
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'canManage' => $canManage, 'today' => new \DateTimeImmutable('today'),
        ], 'price_promotions');
    }
}
