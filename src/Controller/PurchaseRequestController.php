<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\PurchaseRequest;
use App\Entity\ThirdParty;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\PurchaseRequestService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Demandes d'achat et propositions de réapprovisionnement. */
class PurchaseRequestController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly PurchaseRequestService $requests,
        private readonly \App\Service\SupplierOfferService $offers,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/achats/reapprovisionnement', name: 'app_replenishment', methods: ['GET', 'POST'])]
    public function replenishment(Request $request): Response
    {
        $this->denyPerm('purchase.view');
        $company = $this->company();
        $user = $this->currentUser();
        $canManage = $this->permissions->can($user, 'purchase.manage');
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        if ($request->isMethod('POST')) {
            $this->denyPerm('purchase.manage');
            $this->checkCsrf($request);
            try {
                $lines = [];
                foreach ((array) $request->request->all('p') as $productId => $row) {
                    if (empty($row['pick'])) {
                        continue;
                    }
                    $lines[] = [
                        'product_id' => (int) $productId,
                        'quantity' => (float) str_replace(',', '.', (string) ($row['qty'] ?? 0)),
                        'supplier_id' => (int) ($row['supplier'] ?? 0) ?: null,
                    ];
                }
                if (!$lines) {
                    throw new \DomainException('Cochez au moins un article à réapprovisionner.');
                }
                $wh = $this->em->getRepository(Warehouse::class)->find((int) $request->request->get('warehouse_id', 0));
                if ($wh && $wh->company?->id !== $company->id) {
                    $wh = null;
                }
                $leadDays = max(0, (int) $request->request->get('lead_days', 0));
                $needed = $leadDays > 0 ? (new \DateTimeImmutable('today'))->modify('+'.$leadDays.' days') : null;
                $req = $this->requests->create($company, $user, $lines, $wh, $needed, 'Réapprovisionnement automatique (seuils de stock)', 'replenishment');
                $this->addFlash('success', sprintf('Demande d’achat %s créée en brouillon.', $req->reference));

                return $this->redirectToRoute('app_purchase_request_show', ['id' => $req->id]);
            } catch (\DomainException $e) {
                $this->addFlash('danger', $e->getMessage());

                return $this->redirectToRoute('app_replenishment');
            }
        }

        return $this->renderPage('purchase_request/replenishment.html.twig', [
            'rows' => $this->requests->proposals($company),
            'warehouses' => $warehouses,
            'suppliers' => $this->suppliers(),
            'canManage' => $canManage,
        ], 'replenishment');
    }

    /** Échéancier des dettes fournisseurs : échéances non soldées des commandes confirmées. */
    #[Route('/achats/echeances', name: 'app_payables', methods: ['GET'])]
    public function payables(): Response
    {
        $this->denyPerm('purchase.view');
        $rows = $this->em->createQueryBuilder()->select('i', 'd')->from(\App\Entity\InvoiceInstallment::class, 'i')
            ->join('i.invoice', 'd')->andWhere('d.company = :c')->andWhere('d.type = :t')->andWhere('d.status NOT IN (:bad)')
            ->andWhere('i.amount - i.paidAmount > 0.0005')
            ->setParameter('c', $this->company())->setParameter('t', 'purchase_order')->setParameter('bad', ['draft', 'cancelled'])
            ->orderBy('i.dueDate', 'ASC')->getQuery()->getResult();
        $today = new \DateTimeImmutable('today');
        $totals = ['overdue' => 0.0, 'week' => 0.0, 'month' => 0.0, 'later' => 0.0];
        foreach ($rows as $i) {
            $rest = (float) $i->amount - (float) $i->paidAmount;
            $days = (int) $today->diff($i->dueDate)->format('%r%a');
            $totals[$days < 0 ? 'overdue' : ($days <= 7 ? 'week' : ($days <= 30 ? 'month' : 'later'))] += $rest;
        }

        return $this->renderPage('purchase_request/payables.html.twig', ['rows' => $rows, 'totals' => $totals, 'today' => $today], 'payables');
    }

    #[Route('/achats/demandes', name: 'app_purchase_requests', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('purchase.view');
        $criteria = ['company' => $this->company()];
        $status = (string) $request->query->get('status', '');
        if (isset(PurchaseRequest::STATUS_LABELS[$status])) {
            $criteria['status'] = $status;
        }

        return $this->renderPage('purchase_request/index.html.twig', [
            'rows' => $this->em->getRepository(PurchaseRequest::class)->findBy($criteria, ['id' => 'DESC'], 200),
            'status' => $status,
            'statuses' => PurchaseRequest::STATUS_LABELS,
            'canManage' => $this->permissions->can($this->currentUser(), 'purchase.manage'),
        ], 'purchase_requests');
    }

    #[Route('/achats/demandes/nouvelle', name: 'app_purchase_request_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyPerm('purchase.manage');
        $company = $this->company();
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $lines = [];
                $products = (array) $request->request->all('product');
                $qtys = (array) $request->request->all('qty');
                $sups = (array) $request->request->all('supplier');
                foreach ($products as $i => $pid) {
                    $qty = (float) str_replace(',', '.', (string) ($qtys[$i] ?? ''));
                    if ((int) $pid <= 0 && $qty <= 0) {
                        continue;
                    }
                    $lines[] = ['product_id' => (int) $pid, 'quantity' => $qty, 'supplier_id' => (int) ($sups[$i] ?? 0) ?: null];
                }
                $wh = $this->em->getRepository(Warehouse::class)->find((int) $request->request->get('warehouse_id', 0));
                $needed = trim((string) $request->request->get('needed_by', ''));
                $neededBy = $needed !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $needed) ?: throw new \DomainException('Date souhaitée invalide.')) : null;
                $req = $this->requests->create($company, $this->currentUser(), $lines, $wh && $wh->company?->id === $company->id ? $wh : null, $neededBy, trim((string) $request->request->get('reason', '')) ?: null);
                if ($request->request->get('submit') === 'submit') {
                    $this->requests->transition($req, 'submitted', $this->currentUser());
                }
                $this->addFlash('success', sprintf('Demande d’achat %s enregistrée (%s).', $req->reference, $req->getStatusLabel()));

                return $this->redirectToRoute('app_purchase_request_show', ['id' => $req->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->renderPage('purchase_request/form.html.twig', [
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true, 'type' => 'stockable'], ['name' => 'ASC']),
            'suppliers' => $this->suppliers(),
            'warehouses' => $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']),
            'error' => $error,
        ], 'purchase_requests');
    }

    #[Route('/achats/demandes/{id}', name: 'app_purchase_request_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('purchase.view');
        $user = $this->currentUser();

        return $this->renderPage('purchase_request/show.html.twig', [
            'req' => $this->find($id),
            'suppliers' => $this->suppliers(),
            'canManage' => $this->permissions->can($user, 'purchase.manage'),
            'canDecide' => $this->requests->canDecide($req = $this->find($id), $user),
            'canOverride' => $this->permissions->canOverrideControls($user),
            'userId' => $user->id,
        ], 'purchase_requests');
    }

    #[Route('/achats/demandes/{id}/action', name: 'app_purchase_request_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $req = $this->find($id);
        $user = $this->currentUser();
        $action = (string) $request->request->get('action', '');
        try {
            if (in_array($action, ['approve', 'reject'], true)) {
                $this->denyPerm('purchase.view');
            } else {
                $this->denyPerm('purchase.manage');
            }
            $note = trim((string) $request->request->get('note', ''));
            switch ($action) {
                case 'submit':
                    $this->requests->transition($req, 'submitted', $user);
                    $this->addFlash('success', 'Demande soumise pour approbation.');
                    break;
                case 'reopen':
                    $this->requests->transition($req, 'draft', $user);
                    $this->addFlash('success', 'Demande repassée en brouillon.');
                    break;
                case 'approve':
                    $this->requests->transition($req, 'approved', $user, $note ?: null);
                    $this->addFlash('success', 'Demande approuvée.');
                    break;
                case 'reject':
                    $this->requests->transition($req, 'rejected', $user, $note);
                    $this->addFlash('success', 'Demande refusée.');
                    break;
                case 'cancel':
                    $this->requests->transition($req, 'cancelled', $user, $note ?: null);
                    $this->addFlash('success', 'Demande annulée.');
                    break;
                case 'suppliers':
                    if (!in_array($req->status, ['draft', 'submitted', 'approved'], true)) {
                        throw new \DomainException('Cette demande n’est plus modifiable.');
                    }
                    $map = (array) $request->request->all('sup');
                    foreach ($req->lines as $l) {
                        $sid = (int) ($map[$l->id] ?? 0);
                        $supplier = $sid ? $this->em->getRepository(ThirdParty::class)->find($sid) : null;
                        if ($supplier && ($supplier->company?->id !== $this->company()->id || !$supplier->isSupplier())) {
                            throw new \DomainException('Fournisseur invalide.');
                        }
                        $l->supplier = $supplier;
                    }
                    $this->em->flush();
                    $this->audit->log('update', 'purchase_request', $req->id, sprintf('Fournisseurs mis à jour sur %s', $req->reference));
                    $this->addFlash('success', 'Fournisseurs enregistrés.');
                    break;
                case 'apply_offers':
                    $n = $this->offers->applyBest($req);
                    $this->addFlash($n ? 'success' : 'warning', $n ? sprintf('Meilleure offre appliquée sur %d ligne(s).', $n) : 'Aucune offre valide pour ces articles.');
                    break;
                case 'convert':
                    $orders = $this->requests->convert($req, $user);
                    $this->addFlash('success', sprintf('%d commande(s) fournisseur(s) créée(s) en brouillon : %s.', count($orders), implode(', ', array_map(fn ($o) => $o->number, $orders))));
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_purchase_request_show', ['id' => $req->id]);
    }

    /** @return list<ThirdParty> */
    private function suppliers(): array
    {
        return $this->em->getRepository(ThirdParty::class)->findBy(['company' => $this->company(), 'type' => 'supplier', 'status' => 'active'], ['name' => 'ASC']);
    }

    private function find(int $id): PurchaseRequest
    {
        $req = $this->em->getRepository(PurchaseRequest::class)->find($id);
        if (!$req || $req->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Demande d’achat introuvable.');
        }

        return $req;
    }
}
