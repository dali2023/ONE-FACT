<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\Brand;
use App\Entity\Reason;
use Doctrine\ORM\EntityManagerInterface;

/** Accès en lecture aux référentiels paramétrables (société active). */
class ReferentialService
{
    public function __construct(private EntityManagerInterface $em, private CompanyContext $context)
    {
    }

    /** @return list<string> */
    public function reasons(string $type): array
    {
        $company = $this->context->getCompany();
        if (!$company) {
            return [];
        }
        $rows = $this->em->getRepository(Reason::class)->findBy(['company' => $company, 'type' => $type, 'active' => true], ['label' => 'ASC']);

        return array_map(static fn (Reason $r) => $r->label, $rows);
    }

    /** @return list<BankAccount> */
    public function banks(): array
    {
        $company = $this->context->getCompany();

        return $company ? $this->em->getRepository(BankAccount::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']) : [];
    }

    /** @return list<Brand> */
    public function brands(): array
    {
        $company = $this->context->getCompany();

        return $company ? $this->em->getRepository(Brand::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']) : [];
    }
}
