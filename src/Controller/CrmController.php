<?php

namespace App\Controller;

use App\Entity\Activity;
use App\Entity\Company;
use App\Entity\Opportunity;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class CrmController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/crm/opportunites', name: 'app_opportunities', methods: ['GET'])]
    public function opportunities(Request $request): Response
    {
        $this->denyPerm('crm.view');
        $user = $this->currentUser();
        $company = $this->company();
        $q = trim((string) $request->query->get('q', ''));
        $view = $request->query->get('view') === 'list' ? 'list' : 'kanban';

        $qb = $this->em->createQueryBuilder()->select('o', 't', 'u')->from(Opportunity::class, 'o')
            ->leftJoin('o.thirdParty', 't')->leftJoin('o.owner', 'u')
            ->andWhere('o.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $qb->andWhere('o.owner = :me')->setParameter('me', $user);
        }
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(o.title) LIKE :q OR LOWER(COALESCE(t.name, \'\')) LIKE :q')->setParameter('q', $term);
        }
        /** @var list<Opportunity> $opportunities */
        $opportunities = $qb->orderBy('o.updatedAt', 'DESC')->getQuery()->getResult();

        $columns = [];
        foreach (Opportunity::STAGES as $key => $meta) {
            $columns[$key] = ['key' => $key, 'label' => $meta['label'], 'color' => $meta['color'], 'probability' => $meta['probability'], 'opportunities' => [], 'total' => 0.0];
        }
        $pipelineTotal = 0.0;
        $weightedTotal = 0.0;
        $wonTotal = 0.0;
        $wonCount = 0;
        $lostCount = 0;
        $openCount = 0;
        foreach ($opportunities as $opp) {
            $columns[$opp->stage]['opportunities'][] = $opp;
            $columns[$opp->stage]['total'] += (float) $opp->amount;
            if ($opp->stage === 'won') {
                $wonTotal += (float) $opp->amount;
                $wonCount++;
            } elseif ($opp->stage === 'lost') {
                $lostCount++;
            } else {
                $pipelineTotal += (float) $opp->amount;
                $weightedTotal += $opp->getWeightedAmount();
                $openCount++;
            }
        }
        $winRate = ($wonCount + $lostCount) > 0 ? round($wonCount / ($wonCount + $lostCount) * 100, 1) : 0.0;

        return $this->renderPage('crm/opportunities.html.twig', [
            'columns' => $columns,
            'opportunities' => $opportunities,
            'view' => $view,
            'q' => $q,
            'kpis' => [
                'pipeline' => $pipelineTotal,
                'weighted' => $weightedTotal,
                'open_count' => $openCount,
                'won_total' => $wonTotal,
                'win_rate' => $winRate,
                'won_count' => $wonCount,
                'lost_count' => $lostCount,
            ],
        ], 'crm_pipeline');
    }

    #[Route('/crm/opportunites/nouvelle', name: 'app_opportunity_new', methods: ['GET', 'POST'])]
    #[Route('/crm/opportunites/{id}/modifier', name: 'app_opportunity_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function opportunityForm(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('crm.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $opp = null;
        if ($id) {
            $opp = $this->em->getRepository(Opportunity::class)->find($id);
            if (!$opp || $opp->company?->id !== $company->id) {
                throw new NotFoundHttpException('Opportunité introuvable.');
            }
            $this->access->assertOpportunityAccess($user, $opp);
        }
        $isNew = $opp === null;
        if ($isNew) {
            $opp = new Opportunity();
            $opp->company = $company;
            $opp->owner = $user;
            $opp->stage = 'new';
            $opp->probability = Opportunity::STAGES['new']['probability'];
            if ($request->query->get('third_party')) {
                $tp = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, 'third_party'));
                if ($tp && $this->access->canAccessThirdParty($user, $tp)) {
                    $opp->thirdParty = $tp;
                    $opp->title = 'Nouvelle opportunité — '.$tp->name;
                }
            }
        }
        $form = $this->oppFormFromEntity($opp);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = $this->oppFormFromRequest($request);
            $errors = $this->validateOpportunity($form, $company, $user);
            if (!$errors) {
                $this->hydrateOpportunity($opp, $form, $user, $company);
                $opp->updatedAt = new \DateTimeImmutable();
                if ($isNew) {
                    $opp->createdAt = new \DateTimeImmutable();
                }
                $this->em->persist($opp);
                $this->em->flush();
                $this->audit->log($isNew ? 'create' : 'update', 'opportunity', $opp->id, sprintf('%s de l’opportunité « %s »', $isNew ? 'Création' : 'Modification', $opp->title), [
                    'stage' => $opp->stage,
                    'amount' => $opp->amount,
                ]);
                $this->addFlash('success', $isNew ? 'L’opportunité a été créée.' : 'L’opportunité a été mise à jour.');

                return $this->redirectToRoute('app_opportunity_show', ['id' => $opp->id]);
            }
        }
        $thirdParties = $this->accessibleThirdParties($user, $company, ['customer', 'prospect']);
        $owners = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);

        return $this->renderPage('crm/opportunity_form.html.twig', [
            'opp' => $opp,
            'isNew' => $isNew,
            'form' => $form,
            'errors' => $errors,
            'thirdParties' => $thirdParties,
            'owners' => $owners,
        ], 'crm_pipeline');
    }

    #[Route('/crm/opportunites/{id}', name: 'app_opportunity_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function opportunityShow(int $id): Response
    {
        $this->denyPerm('crm.view');
        $user = $this->currentUser();
        $company = $this->company();
        $opp = $this->em->getRepository(Opportunity::class)->find($id);
        if (!$opp || $opp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Opportunité introuvable.');
        }
        $this->access->assertOpportunityAccess($user, $opp);
        $activities = $this->em->getRepository(Activity::class)->findBy(['opportunity' => $opp], ['done' => 'ASC', 'dueAt' => 'ASC'], 20);

        return $this->renderPage('crm/opportunity_show.html.twig', [
            'opp' => $opp,
            'activities' => $activities,
            'competitors' => $this->em->getRepository(\App\Entity\Competitor::class)->findBy(['company' => $company], ['name' => 'ASC']),
        ], 'crm_pipeline');
    }

    #[Route('/crm/opportunites/{id}/etape', name: 'app_opportunity_stage', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function opportunityStage(int $id, Request $request): Response
    {
        $this->denyPerm('crm.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $opp = $this->em->getRepository(Opportunity::class)->find($id);
        if (!$opp || $opp->company?->id !== $company->id) {
            throw new NotFoundHttpException('Opportunité introuvable.');
        }
        $this->access->assertOpportunityAccess($user, $opp);
        $token = (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token') ?? '');
        if (!$this->isCsrfTokenValid('app_csrf', $token)) {
            return new JsonResponse(['error' => 'Jeton de sécurité invalide.'], 400);
        }
        $stage = (string) $request->request->get('stage', '');
        if (!isset(Opportunity::STAGES[$stage])) {
            return new JsonResponse(['error' => 'Étape invalide.'], 422);
        }
        $old = $opp->stage;
        $opp->stage = $stage;
        $opp->probability = Opportunity::STAGES[$stage]['probability'];
        if ($stage !== 'lost') {
            $opp->lostReason = null;
        }
        $opp->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'opportunity', $opp->id, sprintf('Étape de l’opportunité « %s » : %s → %s', $opp->title, Opportunity::STAGES[$old]['label'], Opportunity::STAGES[$stage]['label']), [
            'from' => $old,
            'to' => $stage,
        ]);

        return new JsonResponse([
            'ok' => true,
            'stage' => $stage,
            'label' => Opportunity::STAGES[$stage]['label'],
            'probability' => $opp->probability,
        ]);
    }

    #[Route('/crm/activites', name: 'app_activities', methods: ['GET'])]
    public function activities(Request $request): Response
    {
        $this->denyPerm('crm.view');
        $user = $this->currentUser();
        $company = $this->company();
        $view = (string) $request->query->get('view', 'open');
        if (!in_array($view, ['open', 'overdue', 'done', 'all'], true)) {
            $view = 'open';
        }
        $q = trim((string) $request->query->get('q', ''));
        $page = max(1, $this->inputInt($request, 'page', 1));
        $perPage = 12;
        $now = new \DateTimeImmutable();

        $base = $this->em->createQueryBuilder()->from(Activity::class, 'a')->andWhere('a.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $base->andWhere('a.owner = :me')->setParameter('me', $user);
        }
        $counts = ['all' => (int) (clone $base)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult()];
        $counts['open'] = (int) (clone $base)->select('COUNT(a.id)')->andWhere('a.done = false')->getQuery()->getSingleScalarResult();
        $counts['overdue'] = (int) (clone $base)->select('COUNT(a.id)')->andWhere('a.done = false')->andWhere('a.dueAt IS NOT NULL')->andWhere('a.dueAt < :now')->setParameter('now', $now)->getQuery()->getSingleScalarResult();
        $counts['done'] = (int) (clone $base)->select('COUNT(a.id)')->andWhere('a.done = true')->getQuery()->getSingleScalarResult();

        $qb = clone $base;
        if ($view === 'open') {
            $qb->andWhere('a.done = false');
        } elseif ($view === 'overdue') {
            $qb->andWhere('a.done = false')->andWhere('a.dueAt IS NOT NULL')->andWhere('a.dueAt < :now')->setParameter('now', $now);
        } elseif ($view === 'done') {
            $qb->andWhere('a.done = true');
        }
        if ($q !== '') {
            $term = '%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%';
            $qb->andWhere('LOWER(a.subject) LIKE :q OR LOWER(COALESCE(a.notes, \'\')) LIKE :q')->setParameter('q', $term);
        }
        $total = (int) (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        if ($view === 'done') {
            $qb->orderBy('a.completedAt', 'DESC')->addOrderBy('a.dueAt', 'DESC');
        } else {
            $qb->orderBy('a.done', 'ASC')->addOrderBy('a.dueAt', 'ASC');
        }
        /** @var list<Activity> $activities */
        $activities = $qb->select('a', 't', 'o', 'u')->leftJoin('a.thirdParty', 't')->leftJoin('a.opportunity', 'o')->leftJoin('a.owner', 'u')
            ->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

        return $this->renderPage('crm/activities.html.twig', [
            'activities' => $activities,
            'view' => $view,
            'q' => $q,
            'counts' => $counts,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ], 'crm_activities');
    }

    #[Route('/crm/activites/nouvelle', name: 'app_activity_new', methods: ['GET', 'POST'])]
    #[Route('/crm/activites/{id}/modifier', name: 'app_activity_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function activityForm(Request $request, ?int $id = null): Response
    {
        $this->denyPerm('crm.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $activity = null;
        if ($id) {
            $activity = $this->em->getRepository(Activity::class)->find($id);
            if (!$activity || $activity->company?->id !== $company->id) {
                throw new NotFoundHttpException('Activité introuvable.');
            }
            $this->access->assertActivityAccess($user, $activity);
        }
        $isNew = $activity === null;
        if ($isNew) {
            $activity = new Activity();
            $activity->company = $company;
            $activity->owner = $user;
            $activity->type = 'task';
            $activity->dueAt = (new \DateTimeImmutable('tomorrow'))->setTime(9, 0);
            foreach (['third_party', 'opportunity'] as $param) {
                if ($this->inputInt($request, $param)) {
                    if ($param === 'third_party') {
                        $tp = $this->em->getRepository(ThirdParty::class)->find($this->inputInt($request, $param));
                        if ($tp && $this->access->canAccessThirdParty($user, $tp)) {
                            $activity->thirdParty = $tp;
                        }
                    } else {
                        $opp = $this->em->getRepository(Opportunity::class)->find($this->inputInt($request, $param));
                        if ($opp && $this->access->canAccessOpportunity($user, $opp)) {
                            $activity->opportunity = $opp;
                            $activity->thirdParty = $opp->thirdParty;
                        }
                    }
                }
            }
        }
        $form = $this->activityFormFromEntity($activity);
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $form = $this->activityFormFromRequest($request);
            $errors = $this->validateActivity($form, $company, $user);
            if (!$errors) {
                $this->hydrateActivity($activity, $form, $user, $company);
                if ($isNew) {
                    $activity->createdAt = new \DateTimeImmutable();
                    $activity->createdBy = $user;
                }
                $this->em->persist($activity);
                $this->em->flush();
                $this->audit->log($isNew ? 'create' : 'update', 'activity', $activity->id, sprintf('%s de l’activité « %s »', $isNew ? 'Création' : 'Modification', $activity->subject));
                $this->addFlash('success', $isNew ? 'L’activité a été planifiée.' : 'L’activité a été mise à jour.');

                return $this->redirectToRoute('app_activities');
            }
        }
        $thirdParties = $this->accessibleThirdParties($user, $company, ['customer', 'prospect']);
        $oppQb = $this->em->createQueryBuilder()->select('o')->from(Opportunity::class, 'o')->andWhere('o.company = :company')->setParameter('company', $company);
        if ($this->access->isScopedToOwn($user)) {
            $oppQb->andWhere('o.owner = :me')->setParameter('me', $user);
        }
        $opportunities = $oppQb->orderBy('o.title', 'ASC')->getQuery()->getResult();
        $owners = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);

        return $this->renderPage('crm/activity_form.html.twig', [
            'activity' => $activity,
            'isNew' => $isNew,
            'form' => $form,
            'errors' => $errors,
            'thirdParties' => $thirdParties,
            'opportunities' => $opportunities,
            'owners' => $owners,
        ], 'crm_activities');
    }

    #[Route('/crm/activites/{id}/basculer', name: 'app_activity_toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function activityToggle(int $id, Request $request): Response
    {
        $this->denyPerm('crm.manage');
        $user = $this->currentUser();
        $company = $this->company();
        $activity = $this->em->getRepository(Activity::class)->find($id);
        if (!$activity || $activity->company?->id !== $company->id) {
            throw new NotFoundHttpException('Activité introuvable.');
        }
        $this->access->assertActivityAccess($user, $activity);
        $this->checkCsrf($request);
        $activity->done = !$activity->done;
        $activity->completedAt = $activity->done ? new \DateTimeImmutable() : null;
        $this->em->flush();
        $this->audit->log('update', 'activity', $activity->id, sprintf('Activité « %s » marquée %s', $activity->subject, $activity->done ? 'terminée' : 'à faire'));
        $this->addFlash('success', $activity->done ? 'Activité marquée comme terminée.' : 'Activité rouverte.');

        return $this->back($request, 'app_activities');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function accessibleThirdParties(User $user, Company $company, array $types): array
    {
        $qb = $this->em->createQueryBuilder()->select('t')->from(ThirdParty::class, 't')
            ->andWhere('t.company = :company')->andWhere('t.type IN (:types)')
            ->setParameter('company', $company)->setParameter('types', $types);
        if ($this->access->isScopedToOwn($user)) {
            $qb->andWhere('t.owner = :me')->setParameter('me', $user);
        }

        return $qb->orderBy('t.name', 'ASC')->getQuery()->getResult();
    }

    private function oppFormFromEntity(Opportunity $opp): array
    {
        return [
            'title' => $opp->title,
            'thirdParty_id' => $opp->thirdParty?->id,
            'amount' => $opp->amount,
            'stage' => $opp->stage,
            'probability' => $opp->probability,
            'source' => $opp->source ?? '',
            'expectedCloseDate' => $opp->expectedCloseDate?->format('Y-m-d') ?? '',
            'nextAction' => $opp->nextAction ?? '',
            'nextActionDate' => $opp->nextActionDate?->format('Y-m-d') ?? '',
            'owner_id' => $opp->owner?->id,
            'lostReason' => $opp->lostReason ?? '',
            'notes' => $opp->notes ?? '',
        ];
    }

    private function oppFormFromRequest(Request $request): array
    {
        return [
            'title' => trim((string) $request->request->get('title', '')),
            'thirdParty_id' => $request->request->get('thirdParty_id') ?: null,
            'amount' => trim((string) $request->request->get('amount', '0')),
            'stage' => (string) $request->request->get('stage', 'new'),
            'probability' => trim((string) $request->request->get('probability', '')),
            'source' => trim((string) $request->request->get('source', '')),
            'expectedCloseDate' => trim((string) $request->request->get('expectedCloseDate', '')),
            'nextAction' => trim((string) $request->request->get('nextAction', '')),
            'nextActionDate' => trim((string) $request->request->get('nextActionDate', '')),
            'owner_id' => $request->request->get('owner_id') ?: null,
            'lostReason' => trim((string) $request->request->get('lostReason', '')),
            'notes' => trim((string) $request->request->get('notes', '')),
        ];
    }

    private function validateOpportunity(array $form, Company $company, User $user): array
    {
        $errors = [];
        if ($form['title'] === '') {
            $errors['title'] = 'L’objet de l’opportunité est obligatoire.';
        }
        if (!isset(Opportunity::STAGES[$form['stage']])) {
            $errors['stage'] = 'Étape commerciale invalide.';
        }
        if (!is_numeric($form['amount']) || (float) $form['amount'] < 0) {
            $errors['amount'] = 'Le montant estimé doit être un nombre positif.';
        }
        if ($form['probability'] !== '' && (!is_numeric($form['probability']) || (int) $form['probability'] < 0 || (int) $form['probability'] > 100)) {
            $errors['probability'] = 'La probabilité doit être comprise entre 0 et 100.';
        }
        if ($form['thirdParty_id']) {
            $tp = $this->em->getRepository(ThirdParty::class)->find((int) $form['thirdParty_id']);
            if (!$tp || !$this->access->canAccessThirdParty($user, $tp) || !in_array($tp->type, ['customer', 'prospect'], true)) {
                $errors['thirdParty_id'] = 'Client ou prospect invalide.';
            }
        }
        if ($form['owner_id'] && $this->companyContext->getRole($user) !== 'commercial') {
            $owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
            if (!$owner || $owner->company?->id !== $company->id || !$owner->active) {
                $errors['owner_id'] = 'Responsable invalide.';
            }
        }
        foreach (['expectedCloseDate' => 'date prévisionnelle', 'nextActionDate' => 'date de prochaine action'] as $field => $label) {
            if ($form[$field] !== '' && !$this->isValidDate($form[$field])) {
                $errors[$field] = 'La '.$label.' est invalide.';
            }
        }
        if ($form['stage'] === 'lost' && $form['lostReason'] === '') {
            $errors['lostReason'] = 'Indiquez le motif de la perte.';
        }

        return $errors;
    }

    private function hydrateOpportunity(Opportunity $opp, array $form, User $user, Company $company): void
    {
        $opp->title = $form['title'];
        $opp->amount = number_format((float) $form['amount'], 2, '.', '');
        $opp->stage = $form['stage'];
        $probability = $form['stage'] === 'won' ? 100 : ($form['stage'] === 'lost' ? 0 : ($form['probability'] !== '' ? (int) $form['probability'] : Opportunity::STAGES[$form['stage']]['probability']));
        $opp->probability = $probability;
        $opp->source = $form['source'] ?: null;
        $opp->expectedCloseDate = $form['expectedCloseDate'] !== '' ? new \DateTimeImmutable($form['expectedCloseDate']) : null;
        $opp->nextAction = $form['nextAction'] ?: null;
        $opp->nextActionDate = $form['nextActionDate'] !== '' ? new \DateTimeImmutable($form['nextActionDate']) : null;
        $opp->lostReason = $form['stage'] === 'lost' ? ($form['lostReason'] ?: null) : null;
        $opp->notes = $form['notes'] ?: null;
        $opp->thirdParty = $form['thirdParty_id'] ? $this->em->getRepository(ThirdParty::class)->find((int) $form['thirdParty_id']) : null;
        if ($this->companyContext->getRole($user) === 'commercial') {
            $opp->owner = $user;
        } elseif ($form['owner_id']) {
            $opp->owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
        } elseif (!$opp->owner) {
            $opp->owner = $user;
        }
    }

    private function activityFormFromEntity(Activity $a): array
    {
        return [
            'type' => $a->type,
            'subject' => $a->subject,
            'notes' => $a->notes ?? '',
            'dueAt' => $a->dueAt?->format('Y-m-d\TH:i') ?? '',
            'done' => $a->done,
            'thirdParty_id' => $a->thirdParty?->id,
            'opportunity_id' => $a->opportunity?->id,
            'owner_id' => $a->owner?->id,
        ];
    }

    private function activityFormFromRequest(Request $request): array
    {
        return [
            'type' => (string) $request->request->get('type', 'task'),
            'subject' => trim((string) $request->request->get('subject', '')),
            'notes' => trim((string) $request->request->get('notes', '')),
            'dueAt' => trim((string) $request->request->get('dueAt', '')),
            'done' => $request->request->getBoolean('done'),
            'thirdParty_id' => $request->request->get('thirdParty_id') ?: null,
            'opportunity_id' => $request->request->get('opportunity_id') ?: null,
            'owner_id' => $request->request->get('owner_id') ?: null,
        ];
    }

    private function validateActivity(array $form, Company $company, User $user): array
    {
        $errors = [];
        if (!isset(Activity::TYPES[$form['type']])) {
            $errors['type'] = 'Type d’activité invalide.';
        }
        if ($form['subject'] === '') {
            $errors['subject'] = 'L’objet est obligatoire.';
        }
        if ($form['dueAt'] !== '' && !$this->isValidDateTime($form['dueAt'])) {
            $errors['dueAt'] = 'La date d’échéance est invalide.';
        }
        if ($form['thirdParty_id']) {
            $tp = $this->em->getRepository(ThirdParty::class)->find((int) $form['thirdParty_id']);
            if (!$tp || !$this->access->canAccessThirdParty($user, $tp)) {
                $errors['thirdParty_id'] = 'Tiers invalide.';
            }
        }
        if ($form['opportunity_id']) {
            $opp = $this->em->getRepository(Opportunity::class)->find((int) $form['opportunity_id']);
            if (!$opp || !$this->access->canAccessOpportunity($user, $opp)) {
                $errors['opportunity_id'] = 'Opportunité invalide.';
            }
        }
        if ($form['owner_id'] && $this->companyContext->getRole($user) !== 'commercial') {
            $owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
            if (!$owner || $owner->company?->id !== $company->id || !$owner->active) {
                $errors['owner_id'] = 'Responsable invalide.';
            }
        }

        return $errors;
    }

    private function hydrateActivity(Activity $activity, array $form, User $user, Company $company): void
    {
        $activity->type = $form['type'];
        $activity->subject = $form['subject'];
        $activity->notes = $form['notes'] ?: null;
        $activity->dueAt = $form['dueAt'] !== '' ? new \DateTimeImmutable(str_replace('T', ' ', $form['dueAt'])) : null;
        if ($form['done'] !== $activity->done) {
            $activity->completedAt = $form['done'] ? new \DateTimeImmutable() : null;
        }
        $activity->done = (bool) $form['done'];
        $activity->thirdParty = $form['thirdParty_id'] ? $this->em->getRepository(ThirdParty::class)->find((int) $form['thirdParty_id']) : null;
        $activity->opportunity = $form['opportunity_id'] ? $this->em->getRepository(Opportunity::class)->find((int) $form['opportunity_id']) : null;
        if ($form['opportunity_id'] && $activity->opportunity && !$activity->thirdParty) {
            $activity->thirdParty = $activity->opportunity->thirdParty;
        }
        if ($this->companyContext->getRole($user) === 'commercial') {
            $activity->owner = $user;
        } elseif ($form['owner_id']) {
            $activity->owner = $this->em->getRepository(User::class)->find((int) $form['owner_id']);
        } elseif (!$activity->owner) {
            $activity->owner = $user;
        }
    }

    private function isValidDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d instanceof \DateTimeImmutable && $d->format('Y-m-d') === $value;
    }

    private function isValidDateTime(string $value): bool
    {
        $normalized = str_replace('T', ' ', $value);
        foreach (['Y-m-d H:i', 'Y-m-d\TH:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $normalized);
            if ($d instanceof \DateTimeImmutable) {
                return true;
            }
        }

        return false;
    }
}
