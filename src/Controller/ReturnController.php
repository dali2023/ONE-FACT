<?php

namespace App\Controller;

use App\Entity\CommercialDocument;
use App\Entity\ReturnNote;
use App\Entity\ReturnNoteLine;
use App\Entity\Warehouse;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\ReturnService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Bons de retour client / fournisseur. */
class ReturnController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly ReturnService $returns,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/retours', name: 'app_returns', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $criteria = ['company' => $this->company()];
        $kind = (string) $request->query->get('kind', '');
        $status = (string) $request->query->get('status', '');
        if (isset(ReturnNote::KINDS[$kind])) {
            $criteria['kind'] = $kind;
        }
        if (isset(ReturnNote::STATUS_LABELS[$status])) {
            $criteria['status'] = $status;
        }

        return $this->renderPage('return/index.html.twig', [
            'rows' => $this->em->getRepository(ReturnNote::class)->findBy($criteria, ['id' => 'DESC'], 200),
            'kind' => $kind,
            'status' => $status,
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
        ], 'stock_returns');
    }

    #[Route('/retours/nouveau', name: 'app_return_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyPerm('stock.manage');
        $company = $this->company();
        $kind = (string) $request->query->get('kind', $request->request->get('kind', 'customer'));
        if (!isset(ReturnNote::KINDS[$kind])) {
            $kind = 'customer';
        }
        $source = null;
        $sourceId = $this->inputInt($request, 'source', (int) $request->request->get('source', 0));
        if ($sourceId > 0) {
            $source = $this->em->getRepository(CommercialDocument::class)->find($sourceId);
            if (!$source || $source->company?->id !== $company->id || !in_array($source->type, ReturnService::SOURCE_TYPES[$kind], true)) {
                $source = null;
            }
        }
        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['company' => $company, 'active' => true], ['id' => 'ASC']);
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $wh = $this->em->getRepository(Warehouse::class)->find((int) $request->request->get('warehouse_id', 0));
                $qh = (int) $request->request->get('quarantine_id', 0) ? $this->em->getRepository(Warehouse::class)->find((int) $request->request->get('quarantine_id')) : null;
                if (!$wh || $wh->company?->id !== $company->id || ($qh && $qh->company?->id !== $company->id)) {
                    throw new \DomainException('Dépôt invalide.');
                }
                $lines = [];
                $all = $request->request->all();
                foreach ((array) ($all['l'] ?? []) as $row) {
                    $qty = (float) str_replace(',', '.', (string) ($row['qty'] ?? ''));
                    if ($qty <= 0) {
                        continue;
                    }
                    $lines[] = [
                        'source_line_id' => (int) ($row['source_line'] ?? 0) ?: null,
                        'product_id' => (int) ($row['product'] ?? 0),
                        'variant_id' => (int) ($row['variant'] ?? 0) ?: null,
                        'quantity' => $qty,
                        'reason' => (string) ($row['reason'] ?? 'other'),
                        'condition' => (string) ($row['condition'] ?? 'good'),
                        'destination' => (string) ($row['destination'] ?? 'restock'),
                        'lot' => trim((string) ($row['lot'] ?? '')) ?: null,
                        'expiry' => trim((string) ($row['expiry'] ?? '')) ?: null,
                    ];
                }
                $ret = $this->returns->create($company, $this->currentUser(), $kind, $wh, $qh, $source, $lines, trim((string) $request->request->get('note', '')) ?: null);
                $this->addFlash('success', sprintf('%s %s enregistré en brouillon.', $ret->getKindLabel(), $ret->reference));

                return $this->redirectToRoute('app_return_show', ['id' => $ret->id]);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->renderPage('return/form.html.twig', [
            'kind' => $kind,
            'source' => $source,
            'sources' => $this->returns->eligibleSources($company, $kind),
            'rows' => $source ? $this->returns->returnableLines($source) : [],
            'warehouses' => $warehouses,
            'reasons' => ReturnNoteLine::REASONS,
            'conditions' => ReturnNoteLine::CONDITIONS,
            'destinations' => ReturnNoteLine::DESTINATIONS,
            'error' => $error,
            'posted' => $request->request->all(),
        ], 'stock_returns');
    }

    #[Route('/retours/{id}', name: 'app_return_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('stock.view');
        $user = $this->currentUser();

        return $this->renderPage('return/show.html.twig', [
            'ret' => $this->find($id),
            'canManage' => $this->permissions->can($user, 'stock.manage'),
            'canOverride' => $this->permissions->canOverrideControls($user),
            'userId' => $user->id,
            'reasons' => ReturnNoteLine::REASONS,
            'conditions' => ReturnNoteLine::CONDITIONS,
            'destinations' => ReturnNoteLine::DESTINATIONS,
        ], 'stock_returns');
    }

    #[Route('/retours/{id}/action', name: 'app_return_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(Request $request, int $id): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $ret = $this->find($id);
        $user = $this->currentUser();
        try {
            switch ((string) $request->request->get('action', '')) {
                case 'validate':
                    $this->returns->validate($ret, $user, $request->request->getBoolean('credit_note'));
                    $this->addFlash('success', 'Retour validé : stock mis à jour'.($ret->creditNote ? ' et avoir '.$ret->creditNote->number.' généré (brouillon).' : '.'));
                    break;
                case 'credit_note':
                    $credit = $this->returns->createCreditNote($ret, $user);
                    $this->addFlash('success', sprintf('Avoir %s généré en brouillon.', $credit->number));
                    break;
                case 'cancel':
                    $this->returns->cancel($ret, $user);
                    $this->addFlash('success', 'Retour annulé.');
                    break;
                default:
                    throw new \DomainException('Action inconnue.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_return_show', ['id' => $ret->id]);
    }

    private function find(int $id): ReturnNote
    {
        $ret = $this->em->getRepository(ReturnNote::class)->find($id);
        if (!$ret || $ret->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Bon de retour introuvable.');
        }

        return $ret;
    }
}
