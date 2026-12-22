<?php

namespace App\Controller;

use App\Entity\SalesTarget;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AmountService;
use App\Service\AnalyticsService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Objectifs mensuels de chiffre d'affaires HT (société et par commercial) avec réalisé. */
class SalesTargetController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly AnalyticsService $analytics)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/objectifs', name: 'app_sales_targets', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('sales.manage');
        $company = $this->company();
        $year = (int) $request->query->get('year', date('Y'));
        $year = max(2000, min(2100, $year));
        $users = $this->em->getRepository(User::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $existing = [];
            foreach ($this->em->getRepository(SalesTarget::class)->findBy(['company' => $company, 'year' => $year]) as $t) {
                $existing[$t->month.'-'.($t->owner?->id ?? 0)] = $t;
            }
            $values = (array) $request->request->all('t');
            foreach ($values as $ownerId => $months) {
                $owner = (int) $ownerId > 0 ? $this->em->getRepository(User::class)->findOneBy(['id' => (int) $ownerId, 'company' => $company]) : null;
                if ((int) $ownerId > 0 && !$owner) {
                    continue;
                }
                foreach ((array) $months as $m => $raw) {
                    $m = (int) $m;
                    $raw = str_replace([' ', ','], ['', '.'], (string) $raw);
                    if ($m < 1 || $m > 12) {
                        continue;
                    }
                    $key = $m.'-'.((int) $ownerId);
                    $amount = is_numeric($raw) ? max(0.0, (float) $raw) : 0.0;
                    $t = $existing[$key] ?? null;
                    if ($amount <= 0) {
                        if ($t) {
                            $this->em->remove($t);
                        }
                        continue;
                    }
                    if (!$t) {
                        $t = new SalesTarget();
                        $t->company = $company;
                        $t->owner = $owner;
                        $t->year = $year;
                        $t->month = $m;
                        $this->em->persist($t);
                    }
                    $t->amount = AmountService::toStorageString($company, $amount);
                }
            }
            $this->em->flush();
            $this->audit->log('sales_target.update', 'SalesTarget', null, 'Objectifs '.$year.' mis à jour');
            $this->addFlash('success', 'Objectifs '.$year.' enregistrés.');

            return $this->redirectToRoute('app_sales_targets', ['year' => $year]);
        }

        $targets = [];
        foreach ($this->em->getRepository(SalesTarget::class)->findBy(['company' => $company, 'year' => $year]) as $t) {
            $targets[($t->owner?->id ?? 0)][$t->month] = (float) $t->amount;
        }
        // Réalisé mensuel (société) pour l'année
        $actual = [];
        $byOwnerActual = [];
        for ($m = 1; $m <= 12; ++$m) {
            $from = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $m));
            if ($from > new \DateTimeImmutable('today')) {
                break;
            }
            $s = $this->analytics->sales($company, $from, $from->modify('first day of next month'));
            $actual[$m] = $s['revenue'];
            foreach ($s['byOwner'] as $n => $v) {
                $byOwnerActual[$n][$m] = $v;
            }
        }
        return $this->renderPage('sales_target/index.html.twig', ['year' => $year, 'users' => $users, 'targets' => $targets, 'actual' => $actual, 'byOwnerActual' => $byOwnerActual, 'decimals' => AmountService::decimalsFor($company)], 'sales_targets');
    }
}
