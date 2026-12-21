<?php

namespace App\Controller;

use App\Entity\Currency;
use App\Entity\ExchangeRate;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\CurrencyService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Devises activées et taux de change. */
class CurrencyController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly CurrencyService $currencies)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/admin/devises', name: 'app_currencies', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $b = $request->request;
            try {
                if ($id = (int) $b->get('toggle')) {
                    $c = $this->em->getRepository(Currency::class)->findOneBy(['id' => $id, 'company' => $company]);
                    if ($c) {
                        $c->active = !$c->active;
                        $this->em->flush();
                    }
                } else {
                    $date = trim((string) $b->get('date')) !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $b->get('date')) ?: throw new \DomainException('Date invalide.')) : null;
                    $this->currencies->save($company, (string) $b->get('code'), (string) $b->get('name'), (float) str_replace(',', '.', (string) $b->get('rate')), $date);
                    $this->addFlash('success', 'Taux enregistré.');
                }
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_currencies');
        }

        return $this->renderPage('admin/currencies.html.twig', [
            'rows' => $this->em->getRepository(Currency::class)->findBy(['company' => $company], ['code' => 'ASC']),
            'history' => $this->em->getRepository(ExchangeRate::class)->findBy(['company' => $company], ['effectiveDate' => 'DESC', 'id' => 'DESC'], 40),
            'base' => $company->currency,
        ], 'admin_currencies');
    }
}
