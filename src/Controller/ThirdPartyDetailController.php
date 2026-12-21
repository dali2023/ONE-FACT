<?php

namespace App\Controller;

use App\Entity\ThirdParty;
use App\Entity\ThirdPartyAddress;
use App\Entity\ThirdPartyContact;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\ThirdPartyMergeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Contacts et adresses multiples, détection de doublons et fusion. */
class ThirdPartyDetailController extends BaseController
{
    public function __construct(EntityManagerInterface $em, PermissionService $permissions, AccessService $access, AuditService $audit, private readonly ThirdPartyMergeService $merger)
    {
        parent::__construct($em, $permissions, $access, $audit);
    }

    private function tp(int $id): ThirdParty
    {
        $tp = $this->em->getRepository(ThirdParty::class)->find($id);
        if (!$tp || $tp->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Tiers introuvable.');
        }
        $this->access->assertThirdPartyAccess($this->currentUser(), $tp);

        return $tp;
    }

    #[Route('/tiers/{id}/contacts', name: 'app_thirdparty_contacts', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function contacts(Request $request, int $id): Response
    {
        $this->denyPerm('thirdparty.manage');
        $this->checkCsrf($request);
        $tp = $this->tp($id);
        $b = $request->request;
        if ($b->get('op') === 'remove') {
            foreach ($tp->contacts as $c) {
                if ($c->id === (int) $b->get('contact_id')) {
                    $tp->contacts->removeElement($c);
                }
            }
        } else {
            $name = mb_substr(trim((string) $b->get('name')), 0, 160);
            $email = trim((string) $b->get('email'));
            if ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                $this->addFlash('error', 'Nom obligatoire et e-mail valide.');

                return $this->redirectToRoute('app_thirdparty_show', ['id' => $id]);
            }
            $c = new ThirdPartyContact();
            $c->thirdParty = $tp;
            $c->name = $name;
            $c->role = mb_substr(trim((string) $b->get('role')), 0, 80) ?: null;
            $c->email = $email ?: null;
            $c->phone = mb_substr(trim((string) $b->get('phone')), 0, 40) ?: null;
            $tp->contacts->add($c);
            $this->addFlash('success', 'Contact ajouté.');
        }
        $this->em->flush();

        return $this->redirectToRoute('app_thirdparty_show', ['id' => $id]);
    }

    #[Route('/tiers/{id}/adresses', name: 'app_thirdparty_addresses', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addresses(Request $request, int $id): Response
    {
        $this->denyPerm('thirdparty.manage');
        $this->checkCsrf($request);
        $tp = $this->tp($id);
        $b = $request->request;
        if ($b->get('op') === 'remove') {
            foreach ($tp->addresses as $a) {
                if ($a->id === (int) $b->get('address_id')) {
                    $tp->addresses->removeElement($a);
                }
            }
        } else {
            $addr = mb_substr(trim((string) $b->get('address')), 0, 255);
            $kind = (string) $b->get('kind');
            if ($addr === '' || !isset(ThirdPartyAddress::KINDS[$kind])) {
                $this->addFlash('error', 'Adresse et type obligatoires.');

                return $this->redirectToRoute('app_thirdparty_show', ['id' => $id]);
            }
            $a = new ThirdPartyAddress();
            $a->thirdParty = $tp;
            $a->kind = $kind;
            $a->label = mb_substr(trim((string) $b->get('label')), 0, 120) ?: null;
            $a->address = $addr;
            $a->postalCode = mb_substr(trim((string) $b->get('postalCode')), 0, 20) ?: null;
            $a->city = mb_substr(trim((string) $b->get('city')), 0, 120) ?: null;
            $a->country = mb_substr(trim((string) $b->get('country')), 0, 80) ?: null;
            $tp->addresses->add($a);
            $this->addFlash('success', 'Adresse ajoutée.');
        }
        $this->em->flush();

        return $this->redirectToRoute('app_thirdparty_show', ['id' => $id]);
    }

    #[Route('/tiers/doublons', name: 'app_thirdparty_duplicates', methods: ['GET', 'POST'])]
    public function duplicates(Request $request): Response
    {
        $this->denyPerm('thirdparty.manage');
        $company = $this->company();
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $repo = $this->em->getRepository(ThirdParty::class);
            $keep = $repo->findOneBy(['id' => (int) $request->request->get('keep'), 'company' => $company]);
            $drop = $repo->findOneBy(['id' => (int) $request->request->get('drop'), 'company' => $company]);
            try {
                if (!$keep || !$drop) {
                    throw new \DomainException('Tiers introuvable.');
                }
                $n = $this->merger->merge($keep, $drop, $this->currentUser());
                $this->addFlash('success', sprintf('Fiches fusionnées dans %s (%d élément(s) lié(s) reporté(s)).', $keep->name, $n));
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }

            return $this->redirectToRoute('app_thirdparty_duplicates');
        }

        return $this->renderPage('thirdparty/duplicates.html.twig', ['groups' => $this->merger->findDuplicates($company)], 'thirdparties');
    }
}
