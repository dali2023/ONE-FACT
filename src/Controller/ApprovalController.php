<?php

namespace App\Controller;

use App\Entity\ApprovalRequest;
use App\Service\AccessService;
use App\Service\ApprovalService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Boîte des approbations et paramétrage du workflow (activable / désactivable par société). */
class ApprovalController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly ApprovalService $approvals,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/approbations', name: 'app_approvals', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('dashboard.view');
        $company = $this->company();
        $user = $this->currentUser();
        $canDecide = $this->approvals->canDecide($user);
        $tab = (string) $request->query->get('tab', $canDecide ? 'pending' : 'mine');
        $qb = $this->em->createQueryBuilder()->select('r', 'd')->from(ApprovalRequest::class, 'r')->join('r.document', 'd')
            ->andWhere('r.company = :c')->setParameter('c', $company)->orderBy('r.id', 'DESC')->setMaxResults(200);
        if ($tab === 'pending' && $canDecide) {
            $qb->andWhere('r.status = :s')->setParameter('s', 'pending');
        } elseif ($tab === 'history' && $canDecide) {
            $qb->andWhere('r.status != :s')->setParameter('s', 'pending');
        } else {
            $tab = 'mine';
            $qb->andWhere('r.requestedBy = :u')->setParameter('u', $user);
        }

        return $this->renderPage('approval/index.html.twig', [
            'rows' => $qb->getQuery()->getResult(),
            'tab' => $tab,
            'canDecide' => $canDecide,
            'enabled' => $this->approvals->isEnabled($company),
            'pendingCount' => $this->approvals->pendingCount($company),
            'userId' => $user->id,
            'canOverride' => $this->permissions->canOverrideControls($user),
        ], 'approvals');
    }

    #[Route('/approbations/{id}/decision', name: 'app_approval_decide', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function decide(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $req = $this->em->getRepository(ApprovalRequest::class)->find($id);
        if (!$req || $req->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Demande introuvable.');
        }
        try {
            $op = (string) $request->request->get('op', '');
            $user = $this->currentUser();
            if ($op === 'cancel') {
                $this->approvals->cancel($req, $user);
                $this->addFlash('success', 'Demande annulée.');
            } else {
                $this->approvals->decide($req, $user, $op === 'approve', trim((string) $request->request->get('note', '')) ?: null);
                $this->addFlash('success', $op === 'approve' ? 'Demande approuvée : le demandeur peut relancer l’action.' : 'Demande refusée.');
            }
        } catch (\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_approvals');
    }

    #[Route('/admin/approbations', name: 'app_approval_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $r = $request->request;
            $num = fn (string $k, float $d): float => max(0.0, (float) str_replace([',', ' '], ['.', ''], (string) $r->get($k, (string) $d)));
            $types = array_values(array_intersect(array_keys(ApprovalService::AMOUNT_TYPES), (array) $r->all('types')));
            $company->approvalConfig = [
                'enabled' => $r->getBoolean('enabled'),
                'exempt_approvers' => $r->getBoolean('exempt_approvers'),
                'amount' => ['enabled' => $r->getBoolean('amount_enabled'), 'threshold' => $num('amount_threshold', 10000), 'types' => $types],
                'discount' => ['enabled' => $r->getBoolean('discount_enabled'), 'threshold' => min(100.0, $num('discount_threshold', 15))],
                'cancellation' => ['enabled' => $r->getBoolean('cancel_enabled'), 'min_amount' => $num('cancel_min', 0)],
            ];
            $this->em->flush();
            $this->audit->log('update', 'company', $company->id, sprintf('Workflow d’approbation %s', $company->approvalConfig['enabled'] ? 'activé' : 'désactivé'), $company->approvalConfig);
            $this->addFlash('success', 'Paramètres d’approbation enregistrés.');

            return $this->redirectToRoute('app_approval_settings');
        }

        return $this->renderPage('approval/settings.html.twig', [
            'cfg' => $this->approvals->config($company),
            'types' => ApprovalService::AMOUNT_TYPES,
        ], 'admin');
    }
}
