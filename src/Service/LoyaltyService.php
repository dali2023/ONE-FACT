<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\LoyaltyEntry;
use App\Entity\ThirdParty;
use Doctrine\ORM\EntityManagerInterface;

class LoyaltyService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function pointsFor(Company $company, float $amount): int
    {
        $per = (float) $company->loyaltyAmountPerPoint;

        return ($company->loyaltyEnabled && $per > 0) ? (int) floor($amount / $per) : 0;
    }

    public function valueOf(Company $company, int $points): float
    {
        return AmountService::roundForCompany($company, $points * (float) $company->loyaltyPointValue);
    }

    public function record(ThirdParty $tp, int $points, string $kind, ?string $reference = null): void
    {
        if ($points === 0) {
            return;
        }
        if ($tp->loyaltyPoints + $points < 0) {
            throw new \DomainException('Solde de points insuffisant.');
        }
        $e = new LoyaltyEntry();
        $e->company = $tp->company;
        $e->thirdParty = $tp;
        $e->points = $points;
        $e->kind = $kind;
        $e->reference = $reference;
        $tp->loyaltyPoints += $points;
        $this->em->persist($e);
        $this->em->flush();
    }
}
