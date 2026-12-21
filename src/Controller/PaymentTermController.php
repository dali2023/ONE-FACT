<?php

namespace App\Controller;

use App\Entity\PaymentTerm;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Conditions de règlement à échéances multiples (acompte + solde, 3 × 30/60/90, fin de mois…). */
class PaymentTermController extends BaseController
{
    private const PRESETS = [
        ['code' => 'FM30', 'name' => '30 jours fin de mois', 'installments' => [['percent' => 100, 'days' => 30, 'endOfMonth' => true, 'label' => 'Solde']]],
        ['code' => 'A30S70', 'name' => '30 % à la commande, solde à 30 jours', 'installments' => [['percent' => 30, 'days' => 0, 'endOfMonth' => false, 'label' => 'Acompte'], ['percent' => 70, 'days' => 30, 'endOfMonth' => false, 'label' => 'Solde']]],
        ['code' => '3X', 'name' => '3 échéances 30 / 60 / 90 jours', 'installments' => [['percent' => 34, 'days' => 30, 'endOfMonth' => false, 'label' => ''], ['percent' => 33, 'days' => 60, 'endOfMonth' => false, 'label' => ''], ['percent' => 33, 'days' => 90, 'endOfMonth' => false, 'label' => '']]],
        ['code' => '50-50', 'name' => '50 % comptant, 50 % à 60 jours fin de mois', 'installments' => [['percent' => 50, 'days' => 0, 'endOfMonth' => false, 'label' => 'Comptant'], ['percent' => 50, 'days' => 60, 'endOfMonth' => true, 'label' => 'Solde']]],
    ];

    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/admin/conditions-reglement', name: 'app_payment_terms', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $op = (string) $request->request->get('op', '');
                if ($op === 'presets') {
                    $n = 0;
                    foreach (self::PRESETS as $p) {
                        if (!$this->em->getRepository(PaymentTerm::class)->findOneBy(['company' => $company, 'code' => $p['code']])) {
                            $t = new PaymentTerm();
                            $t->company = $company;
                            $t->code = $p['code'];
                            $t->name = $p['name'];
                            $t->installments = $p['installments'];
                            $this->em->persist($t);
                            ++$n;
                        }
                    }
                    $this->em->flush();
                    $this->addFlash('success', sprintf('%d modèle(s) ajouté(s).', $n));
                } elseif ($op === 'save') {
                    $name = trim((string) $request->request->get('name', ''));
                    $code = strtoupper(trim((string) $request->request->get('code', '')));
                    if ($name === '' || !preg_match('/^[A-Z0-9_-]{1,30}$/', $code)) {
                        throw new \DomainException('Nom et code (lettres, chiffres, - _) obligatoires.');
                    }
                    if ($this->em->getRepository(PaymentTerm::class)->findOneBy(['company' => $company, 'code' => $code])) {
                        throw new \DomainException('Ce code existe déjà.');
                    }
                    $installments = [];
                    $sum = 0.0;
                    $pcts = (array) $request->request->all('pct');
                    $days = (array) $request->request->all('days');
                    $eom = (array) $request->request->all('eom');
                    $labels = (array) $request->request->all('label');
                    foreach ($pcts as $i => $pct) {
                        $pct = (float) str_replace(',', '.', (string) $pct);
                        if ($pct <= 0) {
                            continue;
                        }
                        $d = (int) ($days[$i] ?? 0);
                        if ($d < 0 || $d > 365) {
                            throw new \DomainException('Délai entre 0 et 365 jours.');
                        }
                        $installments[] = ['percent' => $pct, 'days' => $d, 'endOfMonth' => !empty($eom[$i]), 'label' => mb_substr(trim((string) ($labels[$i] ?? '')), 0, 60)];
                        $sum += $pct;
                    }
                    if (!$installments) {
                        throw new \DomainException('Ajoutez au moins une échéance.');
                    }
                    if (abs($sum - 100) > 0.01) {
                        throw new \DomainException(sprintf('Le total des pourcentages doit faire 100 %% (actuellement %s %%).', rtrim(rtrim(number_format($sum, 2, ',', ''), '0'), ',')));
                    }
                    usort($installments, fn ($a, $b) => $a['days'] <=> $b['days']);
                    $t = new PaymentTerm();
                    $t->company = $company;
                    $t->code = $code;
                    $t->name = mb_substr($name, 0, 120);
                    $t->installments = $installments;
                    $disc = (float) str_replace(',', '.', (string) $request->request->get('early_percent', '0'));
                    $discDays = (int) $request->request->get('early_days', 0);
                    if ($disc < 0 || $disc > 30 || $discDays < 0 || $discDays > 365) {
                        throw new \DomainException('Escompte : taux entre 0 et 30 %, délai entre 0 et 365 jours.');
                    }
                    $t->earlyDiscountPercent = number_format($disc, 2, '.', '');
                    $t->earlyDiscountDays = $disc > 0 ? $discDays : 0;
                    $this->em->persist($t);
                    $this->em->flush();
                    $this->audit->log('create', 'payment_term', $t->id, sprintf('Condition de règlement %s créée : %s', $t->name, $t->getSummary()));
                    $this->addFlash('success', 'Condition de règlement créée.');
                } else {
                    $t = $this->em->getRepository(PaymentTerm::class)->find((int) $request->request->get('id', 0));
                    if (!$t || $t->company?->id !== $company->id) {
                        throw new \DomainException('Condition introuvable.');
                    }
                    $t->active = !$t->active;
                    $this->em->flush();
                    $this->addFlash('success', $t->active ? 'Condition activée.' : 'Condition désactivée.');
                }
            } catch (\DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }

            return $this->redirectToRoute('app_payment_terms');
        }

        return $this->renderPage('admin/payment_terms.html.twig', [
            'terms' => $this->em->getRepository(PaymentTerm::class)->findBy(['company' => $company], ['name' => 'ASC']),
        ], 'admin');
    }
}
