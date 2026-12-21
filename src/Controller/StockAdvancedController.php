<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockHold;
use App\Entity\StockLocation;
use App\Entity\StockLocationQty;
use App\Entity\StockLot;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\LocationService;
use App\Service\PermissionService;
use App\Service\StockHoldService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Emplacements de stock et stock bloqué / quarantaine. */
class StockAdvancedController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly LocationService $locations,
        private readonly StockHoldService $holds,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ───────── Emplacements ─────────

    #[Route('/stocks/emplacements', name: 'app_stock_locations', methods: ['GET'])]
    public function locations(): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $locs = $this->em->getRepository(StockLocation::class)->findBy(['company' => $company], ['warehouse' => 'ASC', 'code' => 'ASC']);
        $contents = $this->em->createQueryBuilder()->select('q', 'l', 'p')->from(StockLocationQty::class, 'q')->join('q.location', 'l')->join('q.product', 'p')
            ->andWhere('l.company = :c')->andWhere('q.quantity > 0')->setParameter('c', $company)->orderBy('l.code')->getQuery()->getResult();
        $byLoc = [];
        foreach ($contents as $q) {
            $byLoc[$q->location->id][] = $q;
        }

        return $this->renderPage('stock/locations.html.twig', [
            'locs' => $locs, 'byLoc' => $byLoc,
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']),
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
        ], 'stock_locations');
    }

    #[Route('/stocks/emplacements/action/{action}', name: 'app_stock_location_action', methods: ['POST'], requirements: ['action' => 'create|putaway|move|toggle'])]
    public function locationAction(Request $request, string $action): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $b = $request->request;
        $company = $this->company();
        $f = static fn (mixed $v) => (float) str_replace([',', ' '], ['.', ''], (string) $v);
        try {
            switch ($action) {
                case 'create':
                    $w = $this->em->getRepository(Warehouse::class)->find((int) $b->get('warehouse_id'));
                    $code = strtoupper(trim((string) $b->get('code')));
                    if (!$w || $w->company?->id !== $company->id || $code === '') {
                        throw new \DomainException('Dépôt et code obligatoires.');
                    }
                    if ($this->em->getRepository(StockLocation::class)->findOneBy(['warehouse' => $w, 'code' => $code])) {
                        throw new \DomainException('Ce code existe déjà dans ce dépôt.');
                    }
                    $l = new StockLocation();
                    $l->company = $company;
                    $l->warehouse = $w;
                    $l->code = mb_substr($code, 0, 40);
                    $l->name = trim((string) $b->get('name')) ?: null;
                    $this->em->persist($l);
                    $this->em->flush();
                    $this->addFlash('success', 'Emplacement créé.');
                    break;
                case 'toggle':
                    $l = $this->loc((int) $b->get('location_id'));
                    $l->active = !$l->active;
                    $this->em->flush();
                    break;
                case 'putaway':
                    [$p, $v] = $this->productVariant($b->get('product_id'));
                    $this->locations->putAway($this->loc((int) $b->get('location_id')), $p, $v, $f($b->get('quantity')));
                    $this->addFlash('success', 'Article rangé.');
                    break;
                case 'move':
                    [$p, $v] = $this->productVariant($b->get('product_id'));
                    $this->locations->transfer($this->loc((int) $b->get('from_id')), $this->loc((int) $b->get('to_id')), $p, $v, $f($b->get('quantity')));
                    $this->addFlash('success', 'Transfert d’emplacement effectué.');
                    break;
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_stock_locations');
    }

    // ───────── Numéros de série ─────────

    #[Route('/stocks/series', name: 'app_stock_serials', methods: ['GET'])]
    public function serials(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $q = trim((string) $request->query->get('q', ''));
        $status = (string) $request->query->get('etat', '');
        $qb = $this->em->createQueryBuilder()->select('s', 'p', 'w', 'c', 'd')->from(\App\Entity\StockSerial::class, 's')
            ->join('s.product', 'p')->leftJoin('s.warehouse', 'w')->leftJoin('s.customer', 'c')->leftJoin('s.outDocument', 'd')
            ->andWhere('s.company = :c')->setParameter('c', $this->company())->orderBy('s.id', 'DESC')->setMaxResults(300);
        if ($q !== '') {
            $qb->andWhere('s.serialNumber LIKE :q OR p.name LIKE :q OR c.name LIKE :q')->setParameter('q', '%'.$q.'%');
        }
        if (isset(\App\Entity\StockSerial::STATUSES[$status])) {
            $qb->andWhere('s.status = :st')->setParameter('st', $status);
        }

        return $this->renderPage('stock/serials.html.twig', ['rows' => $qb->getQuery()->getResult(), 'q' => $q, 'status' => $status, 'statuses' => \App\Entity\StockSerial::STATUSES], 'stock_serials');
    }

    // ───────── Blocages / quarantaine ─────────

    #[Route('/stocks/blocages', name: 'app_stock_holds', methods: ['GET'])]
    public function holds(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $state = (string) $request->query->get('etat', 'active');
        $crit = ['company' => $company];
        if (isset(StockHold::STATES[$state])) {
            $crit['state'] = $state;
        }
        $lots = $this->em->createQueryBuilder()->select('l', 'p', 'w')->from(StockLot::class, 'l')->join('l.product', 'p')->join('l.warehouse', 'w')
            ->andWhere('l.company = :c')->andWhere('l.quantity > l.blocked')->setParameter('c', $company)->orderBy('p.name')->setMaxResults(300)->getQuery()->getResult();

        return $this->renderPage('stock/holds.html.twig', [
            'rows' => $this->em->getRepository(StockHold::class)->findBy($crit, ['id' => 'DESC'], 200), 'state' => $state,
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company], ['name' => 'ASC']),
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']),
            'lots' => $lots,
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
        ], 'stock_holds');
    }

    #[Route('/stocks/blocages/action/{action}', name: 'app_stock_hold_action', methods: ['POST'], requirements: ['action' => 'place|release|scrap'])]
    public function holdAction(Request $request, string $action): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $b = $request->request;
        $company = $this->company();
        try {
            if ($action === 'place') {
                [$p, $v] = $this->productVariant($b->get('product_id'));
                $w = $this->em->getRepository(Warehouse::class)->find((int) $b->get('warehouse_id'));
                if (!$w || $w->company?->id !== $company->id) {
                    throw new \DomainException('Dépôt invalide.');
                }
                $lot = ($lid = (int) $b->get('lot_id')) ? $this->em->getRepository(StockLot::class)->findOneBy(['id' => $lid, 'company' => $company]) : null;
                $this->holds->place($p, $v, $w, $lot, (float) str_replace(',', '.', (string) $b->get('quantity')), (string) $b->get('kind'), (string) $b->get('reason'), $this->currentUser());
                $this->addFlash('success', 'Quantité retirée de la vente.');
            } else {
                $h = $this->em->getRepository(StockHold::class)->findOneBy(['id' => (int) $b->get('hold_id'), 'company' => $company]) ?? throw new NotFoundHttpException();
                $action === 'release' ? $this->holds->release($h, $this->currentUser(), $b->get('note')) : $this->holds->scrap($h, $this->currentUser(), $b->get('note'));
                $this->addFlash('success', $action === 'release' ? 'Stock libéré.' : 'Stock mis au rebut.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_stock_holds');
    }

    private function loc(int $id): StockLocation
    {
        $l = $this->em->getRepository(StockLocation::class)->find($id);
        if (!$l || $l->company?->id !== $this->company()->id) {
            throw new \DomainException('Emplacement invalide.');
        }

        return $l;
    }

    /** « 12 » ou « 12:5 » (article:variante). @return array{0: Product, 1: ?ProductVariant} */
    private function productVariant(mixed $raw): array
    {
        [$pid, $vid] = array_pad(explode(':', (string) $raw), 2, '0');
        $p = $this->em->getRepository(Product::class)->find((int) $pid);
        if (!$p || $p->company?->id !== $this->company()->id) {
            throw new \DomainException('Article invalide.');
        }
        $v = (int) $vid ? $this->em->getRepository(ProductVariant::class)->find((int) $vid) : null;

        return [$p, $v];
    }
}
