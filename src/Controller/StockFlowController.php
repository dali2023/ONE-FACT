<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockInventory;
use App\Entity\StockTransfer;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\StockInventoryService;
use App\Service\StockService;
use App\Service\StockTransferService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Transferts inter-dépôts à statuts et inventaires structurés. */
class StockFlowController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly StockTransferService $transfers,
        private readonly StockInventoryService $inventories,
        private readonly StockService $stock,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    // ───────────────────────── Transferts ─────────────────────────

    #[Route('/stocks/transferts', name: 'app_stock_transfers', methods: ['GET'])]
    public function transferList(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $status = (string) $request->query->get('status', '');
        $criteria = ['company' => $company];
        if (isset(StockTransfer::STATUS_LABELS[$status])) {
            $criteria['status'] = $status;
        }
        $rows = $this->em->getRepository(StockTransfer::class)->findBy($criteria, ['id' => 'DESC'], 200);

        return $this->renderPage('stock/transfers.html.twig', [
            'rows' => $rows,
            'status' => $status,
            'statuses' => StockTransfer::STATUS_LABELS,
            'inTransit' => $this->transfers->inTransitTotal($company),
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
        ], 'stock_transfers');
    }

    #[Route('/stocks/transferts/nouveau', name: 'app_stock_transfer_new', methods: ['GET', 'POST'])]
    public function transferNew(Request $request): Response
    {
        $this->denyPerm('stock.manage');
        $company = $this->company();
        $user = $this->currentUser();
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $error = null;
        $form = ['from_id' => $warehouses[0]->id ?? 0, 'to_id' => $warehouses[1]->id ?? 0, 'reason' => '', 'submit' => 'draft'];
        $formLines = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = [
                'from_id' => $this->inputInt($request, 'from_id', 0, true),
                'to_id' => $this->inputInt($request, 'to_id', 0, true),
                'reason' => trim((string) $request->request->get('reason', '')),
                'submit' => (string) $request->request->get('submit', 'draft'),
            ];
            $items = (array) $request->request->all('item');
            $qtys = (array) $request->request->all('qty');
            $lines = [];
            try {
                $from = $this->em->getRepository(Warehouse::class)->find($form['from_id']);
                $to = $this->em->getRepository(Warehouse::class)->find($form['to_id']);
                if (!$from || !$to || $from->company?->id !== $company->id || $to->company?->id !== $company->id) {
                    throw new \DomainException('Dépôts invalides.');
                }
                foreach ($items as $i => $value) {
                    $qty = (float) str_replace(',', '.', (string) ($qtys[$i] ?? ''));
                    $formLines[] = ['item' => (string) $value, 'qty' => (string) ($qtys[$i] ?? '')];
                    if ($value === '' && $qty <= 0) {
                        continue;
                    }
                    [$product, $variant] = $this->resolveItem((string) $value, $company);
                    $lines[] = ['product' => $product, 'variant' => $variant, 'quantity' => $qty];
                }
                $transfer = $this->transfers->create($company, $user, $from, $to, $lines, $form['reason']);
                if ($form['submit'] === 'request') {
                    $this->transfers->transition($transfer, 'requested', $user);
                }
                $this->addFlash('success', sprintf('Transfert %s créé (%s).', $transfer->reference, $transfer->getStatusLabel()));

                return $this->redirectToRoute('app_stock_transfer_show', ['id' => $transfer->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->renderPage('stock/transfer_form.html.twig', [
            'warehouses' => $warehouses,
            'items' => $this->itemOptions($company),
            'form' => $form,
            'formLines' => $formLines,
            'error' => $error,
        ], 'stock_transfers');
    }

    #[Route('/stocks/transferts/{id}', name: 'app_stock_transfer_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function transferShow(int $id): Response
    {
        $this->denyPerm('stock.view');
        $transfer = $this->findTransfer($id);
        $user = $this->currentUser();

        return $this->renderPage('stock/transfer_show.html.twig', [
            'transfer' => $transfer,
            'canManage' => $this->permissions->can($user, 'stock.manage'),
            'canOverride' => $this->permissions->canOverrideControls($user),
            'userId' => $user->id,
        ], 'stock_transfers');
    }

    #[Route('/stocks/transferts/{id}/action', name: 'app_stock_transfer_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function transferAction(Request $request, int $id): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $transfer = $this->findTransfer($id);
        $user = $this->currentUser();
        $action = (string) $request->request->get('action', '');
        try {
            switch ($action) {
                case 'request':
                    $this->transfers->transition($transfer, 'requested', $user);
                    break;
                case 'reopen':
                    $this->transfers->transition($transfer, 'draft', $user);
                    break;
                case 'validate':
                    $this->transfers->transition($transfer, 'validated', $user);
                    break;
                case 'prepare':
                    $this->transfers->transition($transfer, 'prepared', $user);
                    break;
                case 'cancel':
                    $this->transfers->transition($transfer, 'cancelled', $user);
                    break;
                case 'ship':
                    $shipped = [];
                    foreach ((array) $request->request->all('shipped') as $lineId => $q) {
                        $shipped[(int) $lineId] = (float) str_replace(',', '.', (string) $q);
                    }
                    $this->transfers->ship($transfer, $user, $shipped);
                    break;
                case 'receive':
                    $received = [];
                    foreach ((array) $request->request->all('received') as $lineId => $q) {
                        $received[(int) $lineId] = (float) str_replace(',', '.', (string) $q);
                    }
                    $this->transfers->receive($transfer, $user, $received);
                    break;
                case 'close':
                    $this->transfers->close($transfer, $user, (string) $request->request->get('note', ''));
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
            $this->addFlash('success', sprintf('Transfert %s : %s.', $transfer->reference, mb_strtolower($transfer->getStatusLabel())));
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_stock_transfer_show', ['id' => $transfer->id]);
    }

    // ───────────────────────── Inventaires ─────────────────────────

    #[Route('/stocks/inventaires', name: 'app_stock_inventories', methods: ['GET', 'POST'])]
    public function inventoryList(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $company = $this->company();
        $user = $this->currentUser();
        $canManage = $this->permissions->can($user, 'stock.manage');
        $error = null;
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        if ($request->isMethod('POST')) {
            $this->denyPerm('stock.manage');
            $this->checkCsrf($request);
            try {
                $warehouse = $this->em->getRepository(Warehouse::class)->find($this->inputInt($request, 'warehouse_id', 0, true));
                if (!$warehouse || $warehouse->company?->id !== $company->id) {
                    throw new \DomainException('Dépôt invalide.');
                }
                $selection = [];
                if ($request->request->get('scope') === 'selection') {
                    foreach ((array) $request->request->all('item') as $value) {
                        if ($value !== '') {
                            [$product, $variant] = $this->resolveItem((string) $value, $company);
                            $selection[] = ['product' => $product, 'variant' => $variant];
                        }
                    }
                }
                $inventory = $this->inventories->open(
                    $company,
                    $user,
                    trim((string) $request->request->get('name', '')),
                    $warehouse,
                    (string) $request->request->get('scope', 'full'),
                    trim((string) $request->request->get('category', '')) ?: null,
                    $request->request->getBoolean('blind'),
                    $request->request->getBoolean('freeze'),
                    (float) str_replace(',', '.', (string) $request->request->get('threshold', '10')),
                    $selection
                );
                $this->addFlash('success', sprintf('Inventaire %s ouvert : %d ligne(s) à compter.', $inventory->reference, $inventory->lines->count()));

                return $this->redirectToRoute('app_stock_inventory_show', ['id' => $inventory->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }
        $categories = $this->em->createQueryBuilder()->select('DISTINCT p.category')->from(Product::class, 'p')
            ->andWhere('p.company = :c')->andWhere('p.category IS NOT NULL')->setParameter('c', $company)->orderBy('p.category')->getQuery()->getSingleColumnResult();

        return $this->renderPage('stock/inventories.html.twig', [
            'rows' => $this->em->getRepository(StockInventory::class)->findBy(['company' => $company], ['id' => 'DESC'], 100),
            'warehouses' => $warehouses,
            'categories' => $categories,
            'items' => $this->itemOptions($company),
            'scopes' => StockInventory::SCOPES,
            'canManage' => $canManage,
            'error' => $error,
        ], 'stock_inventories');
    }

    #[Route('/stocks/inventaires/{id}', name: 'app_stock_inventory_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function inventoryShow(int $id): Response
    {
        $this->denyPerm('stock.view');
        $inventory = $this->findInventory($id);
        $user = $this->currentUser();
        $gapQty = 0.0;
        $gapValue = 0.0;
        $counted = 0;
        foreach ($inventory->lines as $l) {
            if ($l->getFinal() !== null) {
                ++$counted;
                $gapQty += abs((float) $l->getGap());
                $gapValue += (float) $l->getGap() * (float) $l->unitCost;
            }
        }

        return $this->renderPage('stock/inventory_show.html.twig', [
            'inventory' => $inventory,
            'canManage' => $this->permissions->can($user, 'stock.manage'),
            'canOverride' => $this->permissions->canOverrideControls($user),
            'userId' => $user->id,
            // Comptage en aveugle : le stock théorique n'est visible qu'une fois le comptage terminé.
            'showTheoretical' => !$inventory->blind || in_array($inventory->status, ['review', 'validated'], true),
            'counted' => $counted,
            'gapQty' => round($gapQty, 3),
            'gapValue' => round($gapValue, 3),
        ], 'stock_inventories');
    }

    #[Route('/stocks/inventaires/{id}/action', name: 'app_stock_inventory_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function inventoryAction(Request $request, int $id): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $inventory = $this->findInventory($id);
        $user = $this->currentUser();
        $action = (string) $request->request->get('action', '');
        try {
            $counts = [];
            foreach ((array) $request->request->all('count') as $lineId => $q) {
                $counts[(int) $lineId] = (string) $q;
            }
            switch ($action) {
                case 'save':
                    $n = $this->inventories->saveCounts($inventory, $counts);
                    $this->addFlash('success', sprintf('%d saisie(s) enregistrée(s).', $n));
                    break;
                case 'finish':
                    $this->inventories->saveCounts($inventory, $counts);
                    $this->inventories->finishCount($inventory);
                    $this->addFlash('success', sprintf('Inventaire %s : %s.', $inventory->reference, mb_strtolower($inventory->getStatusLabel())));
                    break;
                case 'validate':
                    if ($inventory->createdBy?->id === $user->id && !$this->permissions->canOverrideControls($user)) {
                        throw new \DomainException('Validation par un responsable : l’initiateur ne peut pas valider seul son inventaire (direction ou administrateur requis).');
                    }
                    $moves = $this->inventories->validate($inventory, $user);
                    $this->addFlash('success', sprintf('Inventaire validé : %d régularisation(s) de stock générée(s).', $moves));
                    break;
                case 'cancel':
                    $this->inventories->cancel($inventory, $user);
                    $this->addFlash('success', 'Inventaire annulé.');
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_stock_inventory_show', ['id' => $inventory->id]);
    }

    // ───────────────────────── Utilitaires ─────────────────────────

    private function findTransfer(int $id): StockTransfer
    {
        $t = $this->em->getRepository(StockTransfer::class)->find($id);
        if (!$t || $t->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Transfert introuvable.');
        }

        return $t;
    }

    private function findInventory(int $id): StockInventory
    {
        $i = $this->em->getRepository(StockInventory::class)->find($id);
        if (!$i || $i->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Inventaire introuvable.');
        }

        return $i;
    }

    /** @return array{0: Product, 1: ?ProductVariant} */
    private function resolveItem(string $value, $company): array
    {
        if (preg_match('/^(\d+):(\d+)$/', $value, $m) !== 1) {
            throw new \DomainException('Article invalide.');
        }
        $product = $this->em->getRepository(Product::class)->find((int) $m[1]);
        if (!$product || $product->company?->id !== $company->id || !$product->isStockable()) {
            throw new \DomainException('Article stockable invalide.');
        }
        $variant = null;
        if ((int) $m[2] > 0) {
            $variant = $this->em->getRepository(ProductVariant::class)->find((int) $m[2]);
            if (!$variant || $variant->product?->id !== $product->id) {
                throw new \DomainException('Variante invalide.');
            }
        }

        return [$product, $variant];
    }

    /** @return list<array{value: string, label: string}> */
    private function itemOptions($company): array
    {
        $out = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']) as $p) {
            if ($p->hasVariants && $p->getActiveVariants()) {
                foreach ($p->getActiveVariants() as $v) {
                    $out[] = ['value' => $p->id.':'.$v->id, 'label' => $p->name.' — '.$v->getLabel().' ('.$v->sku.')'];
                }
            } else {
                $out[] = ['value' => $p->id.':0', 'label' => $p->name.' ('.$p->sku.')'];
            }
        }

        return $out;
    }
}
