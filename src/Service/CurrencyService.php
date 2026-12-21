<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Currency;
use App\Entity\ExchangeRate;
use Doctrine\ORM\EntityManagerInterface;

/** Devises et taux de change (taux = devise de la société pour 1 unité de la devise étrangère). */
class CurrencyService
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly AuditService $audit)
    {
    }

    /** @return list<string> codes sélectionnables (devise de la société + devises actives). */
    public function codes(Company $company): array
    {
        $codes = [$company->currency];
        foreach ($this->em->getRepository(Currency::class)->findBy(['company' => $company, 'active' => true], ['code' => 'ASC']) as $c) {
            $codes[] = $c->code;
        }

        return array_values(array_unique($codes));
    }

    /** Taux applicable à une date (dernier taux dont la date d'effet est antérieure ou égale). */
    public function rateFor(Company $company, string $code, ?\DateTimeImmutable $date = null): float
    {
        if ($code === $company->currency) {
            return 1.0;
        }
        $row = $this->em->createQueryBuilder()->select('r')->from(ExchangeRate::class, 'r')
            ->andWhere('r.company = :c')->andWhere('r.code = :code')->andWhere('r.effectiveDate <= :d')
            ->setParameter('c', $company)->setParameter('code', $code)->setParameter('d', $date ?? new \DateTimeImmutable('today'), 'date_immutable')
            ->orderBy('r.effectiveDate', 'DESC')->addOrderBy('r.id', 'DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($row) {
            return (float) $row->rate;
        }
        $cur = $this->em->getRepository(Currency::class)->findOneBy(['company' => $company, 'code' => $code]);

        return $cur ? (float) $cur->rate : throw new \DomainException(sprintf('Aucun taux de change pour %s : renseignez-le dans Administration › Devises.', $code));
    }

    public function save(Company $company, string $code, string $name, float $rate, ?\DateTimeImmutable $date = null): Currency
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            throw new \DomainException('Code devise ISO sur 3 lettres (ex. USD).');
        }
        if ($code === $company->currency) {
            throw new \DomainException('C’est la devise de la société (taux fixe de 1).');
        }
        if ($rate <= 0) {
            throw new \DomainException('Le taux doit être positif.');
        }
        $cur = $this->em->getRepository(Currency::class)->findOneBy(['company' => $company, 'code' => $code]);
        if (!$cur) {
            $cur = new Currency();
            $cur->company = $company;
            $cur->code = $code;
            $this->em->persist($cur);
        }
        $cur->name = mb_substr(trim($name) ?: $code, 0, 60);
        $date ??= new \DateTimeImmutable('today');
        $latest = $cur->rateDate === null || $date >= $cur->rateDate;
        if ($latest) {
            $cur->rate = number_format($rate, 8, '.', '');
            $cur->rateDate = $date;
        }
        $h = new ExchangeRate();
        $h->company = $company;
        $h->code = $code;
        $h->rate = number_format($rate, 8, '.', '');
        $h->effectiveDate = $date;
        $this->em->persist($h);
        $this->em->flush();
        $this->audit->log('update', 'currency', $cur->id, sprintf('Taux %s = %s %s au %s', $code, number_format($rate, 6, ',', ' '), $company->currency, $date->format('d/m/Y')));

        return $cur;
    }
}
