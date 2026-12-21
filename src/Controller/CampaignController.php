<?php

namespace App\Controller;

use App\Entity\Campaign;
use App\Entity\CampaignTarget;
use App\Entity\Competitor;
use App\Entity\Opportunity;
use App\Entity\OpportunityCompetitor;
use App\Entity\ThirdParty;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Campagnes de prospection et concurrents du CRM. */
class CampaignController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    private function campaign(int $id): Campaign
    {
        $c = $this->em->getRepository(Campaign::class)->find($id);
        if (!$c || $c->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Campagne introuvable.');
        }

        return $c;
    }

    private function date(mixed $v): ?\DateTimeImmutable
    {
        $v = trim((string) $v);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? new \DateTimeImmutable($v) : null;
    }

    #[Route('/crm/campagnes', name: 'app_campaigns', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('crm.view');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->denyPerm('crm.manage');
            $this->checkCsrf($request);
            $b = $request->request;
            $name = mb_substr(trim((string) $b->get('name')), 0, 160);
            $channel = (string) $b->get('channel');
            if ($name === '' || !isset(Campaign::CHANNELS[$channel])) {
                $this->addFlash('error', 'Nom et canal obligatoires.');

                return $this->redirectToRoute('app_campaigns');
            }
            $c = new Campaign();
            $c->company = $company;
            $c->name = $name;
            $c->channel = $channel;
            $c->startDate = $this->date($b->get('start'));
            $c->endDate = $this->date($b->get('end'));
            $c->budget = number_format((float) str_replace(',', '.', (string) $b->get('budget', '0')), 2, '.', '');
            $c->objective = trim((string) $b->get('objective')) ?: null;
            $c->owner = $this->currentUser();
            $this->em->persist($c);
            $this->em->flush();
            $this->audit->log('create', 'campaign', $c->id, 'Création de la campagne '.$c->name);

            return $this->redirectToRoute('app_campaign_show', ['id' => $c->id]);
        }
        $rows = [];
        foreach ($this->em->getRepository(Campaign::class)->findBy(['company' => $company], ['createdAt' => 'DESC']) as $c) {
            $rows[] = ['c' => $c, 'stats' => $this->stats($c)];
        }

        return $this->renderPage('crm/campaigns.html.twig', ['rows' => $rows, 'channels' => Campaign::CHANNELS, 'statuses' => Campaign::STATUSES], 'crm_campaigns');
    }

    /** @return array{targets: int, contacted: int, responded: int, converted: int, opps: int, amount: float, won: float} */
    private function stats(Campaign $c): array
    {
        $s = ['targets' => count($c->targets), 'contacted' => 0, 'responded' => 0, 'converted' => 0, 'opps' => 0, 'amount' => 0.0, 'won' => 0.0];
        foreach ($c->targets as $t) {
            if (in_array($t->status, ['contacted', 'responded', 'converted'], true)) {
                ++$s['contacted'];
            }
            if (in_array($t->status, ['responded', 'converted'], true)) {
                ++$s['responded'];
            }
            if ($t->status === 'converted') {
                ++$s['converted'];
            }
        }
        foreach ($this->em->getRepository(Opportunity::class)->findBy(['campaign' => $c]) as $o) {
            ++$s['opps'];
            $s['amount'] += (float) $o->amount;
            if ($o->stage === 'won') {
                $s['won'] += (float) $o->amount;
            }
        }

        return $s;
    }

    #[Route('/crm/campagnes/{id}', name: 'app_campaign_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('crm.view');
        $c = $this->campaign($id);
        $company = $this->company();
        $targeted = array_map(static fn (CampaignTarget $t) => $t->thirdParty->id, $c->targets->toArray());
        $candidates = array_values(array_filter(
            $this->em->getRepository(ThirdParty::class)->findBy(['company' => $company, 'status' => 'active'], ['name' => 'ASC']),
            static fn (ThirdParty $t) => in_array($t->type, ['customer', 'prospect'], true) && !in_array($t->id, $targeted, true)
        ));

        return $this->renderPage('crm/campaign_show.html.twig', [
            'c' => $c, 'stats' => $this->stats($c), 'candidates' => $candidates,
            'channels' => Campaign::CHANNELS, 'statuses' => Campaign::STATUSES, 'targetStatuses' => CampaignTarget::STATUSES,
        ], 'crm_campaigns');
    }

    #[Route('/crm/campagnes/{id}/action', name: 'app_campaign_action', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function action(Request $request, int $id): Response
    {
        $this->denyPerm('crm.manage');
        $this->checkCsrf($request);
        $c = $this->campaign($id);
        $b = $request->request;
        $op = (string) $b->get('op');
        $repo = $this->em->getRepository(ThirdParty::class);
        try {
            if ($op === 'status') {
                $st = (string) $b->get('status');
                if (isset(Campaign::STATUSES[$st])) {
                    $c->status = $st;
                }
            } elseif ($op === 'add') {
                $ids = array_map('intval', (array) $b->all('third_party_ids'));
                $segment = trim((string) $b->get('segment'));
                $tps = [];
                foreach ($ids as $tid) {
                    $tps[] = $repo->findOneBy(['id' => $tid, 'company' => $c->company]);
                }
                if ($segment !== '') {
                    foreach ($repo->findBy(['company' => $c->company, 'segment' => $segment, 'status' => 'active']) as $t) {
                        if (in_array($t->type, ['customer', 'prospect'], true)) {
                            $tps[] = $t;
                        }
                    }
                }
                $have = array_map(static fn (CampaignTarget $t) => $t->thirdParty->id, $c->targets->toArray());
                $n = 0;
                foreach (array_filter($tps) as $tp) {
                    if (in_array($tp->id, $have, true)) {
                        continue;
                    }
                    $have[] = $tp->id;
                    $t = new CampaignTarget();
                    $t->campaign = $c;
                    $t->thirdParty = $tp;
                    $c->targets->add($t);
                    ++$n;
                }
                $this->addFlash('success', sprintf('%d cible(s) ajoutée(s).', $n));
            } else {
                $t = $this->em->getRepository(CampaignTarget::class)->findOneBy(['id' => (int) $b->get('target_id'), 'campaign' => $c]);
                if (!$t) {
                    throw new \DomainException('Cible introuvable.');
                }
                if ($op === 'remove') {
                    $c->targets->removeElement($t);
                } elseif ($op === 'target_status') {
                    $st = (string) $b->get('status');
                    if (!isset(CampaignTarget::STATUSES[$st])) {
                        throw new \DomainException('Statut invalide.');
                    }
                    $t->status = $st;
                    $t->note = mb_substr(trim((string) $b->get('note')), 0, 255) ?: $t->note;
                    if ($st !== 'targeted' && !$t->contactedAt) {
                        $t->contactedAt = new \DateTimeImmutable();
                    }
                } elseif ($op === 'convert') {
                    $o = new Opportunity();
                    $o->company = $c->company;
                    $o->title = $c->name.' — '.$t->thirdParty->name;
                    $o->thirdParty = $t->thirdParty;
                    $o->campaign = $c;
                    $o->source = 'Campagne';
                    $o->owner = $this->currentUser();
                    $this->em->persist($o);
                    $t->status = 'converted';
                    $t->contactedAt ??= new \DateTimeImmutable();
                    $this->em->flush();
                    $this->audit->log('create', 'opportunity', $o->id, sprintf('Opportunité créée depuis la campagne %s', $c->name));

                    return $this->redirectToRoute('app_opportunity_show', ['id' => $o->id]);
                }
            }
            $this->em->flush();
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_campaign_show', ['id' => $id]);
    }

    #[Route('/crm/concurrents', name: 'app_competitors', methods: ['GET', 'POST'])]
    public function competitors(Request $request): Response
    {
        $this->denyPerm('crm.view');
        $company = $this->company();
        $repo = $this->em->getRepository(Competitor::class);
        if ($request->isMethod('POST')) {
            $this->denyPerm('crm.manage');
            $this->checkCsrf($request);
            $b = $request->request;
            if ($id = (int) $b->get('delete')) {
                $x = $repo->findOneBy(['id' => $id, 'company' => $company]);
                if ($x) {
                    $this->em->remove($x);
                    $this->em->flush();
                }
            } else {
                $name = mb_substr(trim((string) $b->get('name')), 0, 160);
                if ($name === '' || $repo->findOneBy(['company' => $company, 'name' => $name])) {
                    $this->addFlash('error', 'Nom vide ou concurrent déjà existant.');
                } else {
                    $x = new Competitor();
                    $x->company = $company;
                    $x->name = $name;
                    $x->strengths = mb_substr(trim((string) $b->get('strengths')), 0, 255) ?: null;
                    $x->weaknesses = mb_substr(trim((string) $b->get('weaknesses')), 0, 255) ?: null;
                    $this->em->persist($x);
                    $this->em->flush();
                }
            }

            return $this->redirectToRoute('app_competitors');
        }
        // Bilan : affaires où le concurrent était en lice.
        $stats = [];
        foreach ($this->em->getRepository(OpportunityCompetitor::class)->findAll() as $oc) {
            if ($oc->competitor?->company?->id !== $company->id) {
                continue;
            }
            $k = $oc->competitor->id;
            $stats[$k] ??= ['total' => 0, 'won' => 0, 'lost' => 0];
            ++$stats[$k]['total'];
            if ($oc->opportunity?->stage === 'won') {
                ++$stats[$k]['won'];
            } elseif ($oc->opportunity?->stage === 'lost') {
                ++$stats[$k]['lost'];
            }
        }

        return $this->renderPage('crm/competitors.html.twig', ['competitors' => $repo->findBy(['company' => $company], ['name' => 'ASC']), 'stats' => $stats], 'crm_competitors');
    }

    #[Route('/crm/opportunites/{id}/concurrents', name: 'app_opportunity_competitor', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function opportunityCompetitor(Request $request, int $id): Response
    {
        $this->denyPerm('crm.manage');
        $this->checkCsrf($request);
        $opp = $this->em->getRepository(Opportunity::class)->find($id);
        if (!$opp || $opp->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Opportunité introuvable.');
        }
        $this->access->assertOpportunityAccess($this->currentUser(), $opp);
        $comp = $this->em->getRepository(Competitor::class)->findOneBy(['id' => (int) $request->request->get('competitor_id'), 'company' => $opp->company]);
        if ($comp) {
            $existing = null;
            foreach ($opp->competitors as $oc) {
                if ($oc->competitor->id === $comp->id) {
                    $existing = $oc;
                }
            }
            if ($request->request->get('op') === 'remove') {
                if ($existing) {
                    $opp->competitors->removeElement($existing);
                }
            } else {
                $existing ??= new OpportunityCompetitor();
                $existing->opportunity = $opp;
                $existing->competitor = $comp;
                $price = str_replace(',', '.', trim((string) $request->request->get('price')));
                $existing->price = is_numeric($price) ? number_format((float) $price, 2, '.', '') : null;
                $existing->note = mb_substr(trim((string) $request->request->get('note')), 0, 255) ?: null;
                if (!$existing->id) {
                    $opp->competitors->add($existing);
                }
            }
            $this->em->flush();
        }

        return $this->redirectToRoute('app_opportunity_show', ['id' => $id]);
    }
}
