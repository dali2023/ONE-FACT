<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\UnitConversion;
use Doctrine\ORM\EntityManagerInterface;

/** Conversion d'unités via le référentiel (règle propre à l'article prioritaire sur la règle générale). */
class UnitService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function factor(Company $company, string $from, string $to, ?Product $product = null): ?float
    {
        if ($from === $to) {
            return 1.0;
        }
        $repo = $this->em->getRepository(UnitConversion::class);
        foreach ($product ? [$product, null] : [null] as $scope) {
            $direct = $repo->findOneBy(['company' => $company, 'fromUnit' => $from, 'toUnit' => $to, 'product' => $scope]);
            if ($direct) {
                return (float) $direct->factor;
            }
            $inv = $repo->findOneBy(['company' => $company, 'fromUnit' => $to, 'toUnit' => $from, 'product' => $scope]);
            if ($inv && (float) $inv->factor > 0) {
                return 1 / (float) $inv->factor;
            }
        }

        return null;
    }

    public function convert(float $qty, Company $company, string $from, string $to, ?Product $product = null): float
    {
        $f = $this->factor($company, $from, $to, $product);
        if ($f === null) {
            throw new \DomainException(sprintf('Aucune conversion %s → %s définie.', $from, $to));
        }

        return $qty * $f;
    }
}
