<?php

namespace App\Controller;

use App\Entity\BankAccount;
use App\Entity\Brand;
use App\Entity\Product;
use App\Entity\Reason;
use App\Entity\UnitConversion;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Référentiels paramétrables : motifs, marques, banques, conversions d'unités. */
class ReferentialController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/admin/referentiels', name: 'app_referentials', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('admin.settings');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try {
                $this->handle($request, $company);
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_referentials', ['tab' => (string) $request->request->get('entity')]);
        }
        $by = ['company' => $company];

        return $this->renderPage('admin/referentials.html.twig', [
            'tab' => (string) $request->query->get('tab', 'reason'),
            'reasons' => $this->em->getRepository(Reason::class)->findBy($by, ['type' => 'ASC', 'label' => 'ASC']),
            'brands' => $this->em->getRepository(Brand::class)->findBy($by, ['name' => 'ASC']),
            'banks' => $this->em->getRepository(BankAccount::class)->findBy($by, ['name' => 'ASC']),
            'conversions' => $this->em->getRepository(UnitConversion::class)->findBy($by, ['fromUnit' => 'ASC']),
            'products' => $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']),
            'types' => Reason::TYPES,
        ], 'admin_referentials');
    }

    private function handle(Request $request, \App\Entity\Company $company): void
    {
        $b = $request->request;
        $entity = (string) $b->get('entity');
        $classes = ['reason' => Reason::class, 'brand' => Brand::class, 'bank' => BankAccount::class, 'unit' => UnitConversion::class];
        if (!isset($classes[$entity])) {
            throw new \DomainException('Référentiel inconnu.');
        }
        $repo = $this->em->getRepository($classes[$entity]);
        if ($id = (int) $b->get('delete')) {
            $o = $repo->findOneBy(['id' => $id, 'company' => $company]);
            if ($o) {
                $this->em->remove($o);
                $this->em->flush();
            }

            return;
        }
        if ($id = (int) $b->get('toggle')) {
            $o = $repo->findOneBy(['id' => $id, 'company' => $company]);
            if ($o && property_exists($o, 'active')) {
                $o->active = !$o->active;
                $this->em->flush();
            }

            return;
        }
        $clean = static fn (mixed $v, int $max = 160) => mb_substr(trim((string) $v), 0, $max);
        switch ($entity) {
            case 'reason':
                $type = (string) $b->get('type');
                $label = $clean($b->get('label'));
                if (!isset(Reason::TYPES[$type]) || $label === '') {
                    throw new \DomainException('Type et libellé obligatoires.');
                }
                $o = new Reason();
                $o->type = $type;
                $o->label = $label;
                break;
            case 'brand':
                $name = $clean($b->get('name'), 120);
                if ($name === '' || $repo->findOneBy(['company' => $company, 'name' => $name])) {
                    throw new \DomainException('Nom de marque vide ou déjà existant.');
                }
                $o = new Brand();
                $o->name = $name;
                break;
            case 'bank':
                $name = $clean($b->get('name'), 120);
                if ($name === '') {
                    throw new \DomainException('Libellé du compte obligatoire.');
                }
                $iban = strtoupper(preg_replace('/\s+/', '', (string) $b->get('iban')) ?? '');
                if ($iban !== '' && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
                    throw new \DomainException('IBAN invalide.');
                }
                $o = new BankAccount();
                $o->name = $name;
                $o->bankName = $clean($b->get('bank_name'), 120) ?: null;
                $o->iban = $iban ?: null;
                $o->bic = strtoupper($clean($b->get('bic'), 11)) ?: null;
                break;
            default:
                $from = $clean($b->get('from_unit'), 20);
                $to = $clean($b->get('to_unit'), 20);
                $factor = (float) str_replace(',', '.', (string) $b->get('factor'));
                if ($from === '' || $to === '' || $from === $to || $factor <= 0) {
                    throw new \DomainException('Unités distinctes et facteur positif obligatoires.');
                }
                $o = new UnitConversion();
                $o->fromUnit = $from;
                $o->toUnit = $to;
                $o->factor = number_format($factor, 6, '.', '');
                $pid = (int) $b->get('product_id');
                $p = $pid ? $this->em->getRepository(Product::class)->find($pid) : null;
                $o->product = $p && $p->company?->id === $company->id ? $p : null;
        }
        $o->company = $company;
        $this->em->persist($o);
        $this->em->flush();
        $this->audit->log('create', $entity, $o->id, sprintf('Référentiel %s : ajout', $entity));
        $this->addFlash('success', 'Enregistré.');
    }
}
