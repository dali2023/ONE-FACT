<?php

namespace App\Controller;

use App\Entity\DunningLevel;
use App\Entity\InvoiceDispute;
use App\Entity\PaymentPromise;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\DunningService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Relances paramétrables, litiges, promesses de paiement et trop-perçus. */
class DunningController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly DunningService $dunning)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/finance/relances', name: 'app_finance_dunning', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('finance.view');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->denyPerm('finance.manage');
            $this->checkCsrf($request);
            try {
                $tab = $this->handle($request, $company);
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
                $tab = (string) $request->request->get('tab', 'levels');
            }

            return $this->redirectToRoute('app_finance_dunning', ['tab' => $tab]);
        }
        $this->dunning->refreshPromises($company);
        $by = ['company' => $company];

        return $this->renderPage('finance/dunning.html.twig', [
            'tab' => (string) $request->query->get('tab', 'levels'),
            'levels' => $this->em->getRepository(DunningLevel::class)->findBy($by, ['level' => 'ASC']),
            'disputes' => $this->em->getRepository(InvoiceDispute::class)->findBy($by, ['openedAt' => 'DESC']),
            'promises' => $this->em->getRepository(PaymentPromise::class)->findBy($by, ['promisedDate' => 'DESC']),
            'overpayments' => $this->dunning->overpayments($company),
            'placeholders' => implode(' ', DunningLevel::PLACEHOLDERS),
            'dStatuses' => InvoiceDispute::STATUSES,
            'pStatuses' => PaymentPromise::STATUSES,
            'canManage' => $this->permissions->can($this->currentUser(), 'finance.manage'),
        ], 'finance_dunning');
    }

    private function handle(Request $request, \App\Entity\Company $company): string
    {
        $b = $request->request;
        $op = (string) $b->get('op');
        $user = $this->currentUser();
        $clean = static fn (mixed $v, int $m = 255) => mb_substr(trim((string) $v), 0, $m);
        switch ($op) {
            case 'level_add':
                $lvl = (int) $b->get('level');
                if ($lvl < 1 || $clean($b->get('label')) === '' || $clean($b->get('body'), 4000) === '') {
                    throw new \DomainException('Niveau, libellé et texte obligatoires.');
                }
                $repo = $this->em->getRepository(DunningLevel::class);
                $l = $repo->findOneBy(['company' => $company, 'level' => $lvl]) ?? new DunningLevel();
                $l->company = $company;
                $l->level = $lvl;
                $l->label = $clean($b->get('label'), 80);
                $l->daysAfterDue = max(0, (int) $b->get('days'));
                $l->subject = $clean($b->get('subject'), 200) ?: 'Relance {numero}';
                $l->body = $clean($b->get('body'), 4000);
                $this->em->persist($l);
                $this->em->flush();
                $this->addFlash('success', 'Niveau enregistré.');

                return 'levels';
            case 'level_delete':
                $l = $this->em->getRepository(DunningLevel::class)->findOneBy(['id' => (int) $b->get('id'), 'company' => $company]);
                if ($l) {
                    $this->em->remove($l);
                    $this->em->flush();
                }

                return 'levels';
            case 'level_defaults':
                if ($this->em->getRepository(DunningLevel::class)->findOneBy(['company' => $company])) {
                    throw new \DomainException('Des niveaux existent déjà.');
                }
                $this->dunning->seedDefaultLevels($company);

                return 'levels';
            case 'dispute_add':
                $inv = $this->dunning->findInvoice($company, (string) $b->get('invoice'));
                $reason = $clean($b->get('reason'));
                $amount = (float) str_replace(',', '.', (string) $b->get('amount'));
                if ($reason === '') {
                    throw new \DomainException('Motif obligatoire.');
                }
                $d = new InvoiceDispute();
                $d->company = $company;
                $d->invoice = $inv;
                $d->reason = $reason;
                $d->amount = number_format($amount > 0 ? $amount : (float) $inv->total, 2, '.', '');
                $d->createdBy = $user;
                $this->em->persist($d);
                $this->em->flush();
                $this->audit->log('create', 'dispute', $d->id, sprintf('Litige ouvert sur %s : %s', $inv->number, $reason));
                $this->addFlash('success', 'Litige ouvert : les relances automatiques sont suspendues sur cette facture.');

                return 'disputes';
            case 'dispute_close':
                $d = $this->em->getRepository(InvoiceDispute::class)->findOneBy(['id' => (int) $b->get('id'), 'company' => $company, 'status' => 'open']);
                $st = (string) $b->get('status');
                if ($d && in_array($st, ['resolved', 'rejected'], true)) {
                    $d->status = $st;
                    $d->resolution = $clean($b->get('resolution'), 2000) ?: null;
                    $d->closedAt = new \DateTimeImmutable();
                    $this->em->flush();
                    $this->audit->log('update', 'dispute', $d->id, sprintf('Litige %s clos (%s)', $d->invoice->number, $st));
                }

                return 'disputes';
            case 'promise_add':
                $inv = $this->dunning->findInvoice($company, (string) $b->get('invoice'));
                $date = (string) $b->get('date');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    throw new \DomainException('Date de promesse invalide.');
                }
                $amount = (float) str_replace(',', '.', (string) $b->get('amount'));
                $p = new PaymentPromise();
                $p->company = $company;
                $p->invoice = $inv;
                $p->promisedDate = new \DateTimeImmutable($date);
                $p->amount = number_format($amount > 0 ? $amount : (float) $inv->total, 2, '.', '');
                $p->note = $clean($b->get('note')) ?: null;
                $p->createdBy = $user;
                $this->em->persist($p);
                $this->em->flush();
                $this->audit->log('create', 'promise', $p->id, sprintf('Promesse de paiement sur %s pour le %s', $inv->number, $date));

                return 'promises';
        }
        throw new \DomainException('Action inconnue.');
    }
}
