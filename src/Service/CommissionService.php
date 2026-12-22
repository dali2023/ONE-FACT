<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\CommissionRule;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Commissions commerciales : base HT des factures soldées de la période (avoirs déduits). */
class CommissionService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function rateFor(Company $company, ?User $user): float
    {
        $repo = $this->em->getRepository(CommissionRule::class);
        if ($user && ($r = $repo->findOneBy(['company' => $company, 'user' => $user]))) {
            return (float) $r->ratePercent;
        }
        $g = $repo->findOneBy(['company' => $company, 'user' => null]);

        return $g ? (float) $g->ratePercent : 0.0;
    }

    /** @return list<array{user: ?User, invoices: int, base: float, rate: float, commission: float}> */
    public function compute(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $docs = $this->em->createQueryBuilder()->select('d')->from(CommercialDocument::class, 'd')
            ->andWhere('d.company = :c')->andWhere('d.type IN (:t)')->andWhere('d.status IN (:s)')
            ->andWhere('d.issueDate BETWEEN :f AND :to')
            ->setParameter('c', $company)->setParameter('t', ['invoice', 'credit_note'])->setParameter('s', ['paid', 'validated', 'partially_paid'])
            ->setParameter('f', $from)->setParameter('to', $to)->getQuery()->getResult();
        $by = [];
        foreach ($docs as $d) {
            $isInvoice = $d->type === 'invoice';
            if ($isInvoice && $d->status !== 'paid') {
                continue; // commission due uniquement sur facture encaissée
            }
            $k = $d->owner?->id ?? 0;
            $by[$k] ??= ['user' => $d->owner, 'invoices' => 0, 'base' => 0.0];
            $base = (float) $d->subtotal * $d->getRate();
            if ($isInvoice) {
                ++$by[$k]['invoices'];
                $by[$k]['base'] += $base;
            } else {
                $by[$k]['base'] -= $base;
            }
        }
        $rows = [];
        foreach ($by as $r) {
            $rate = $this->rateFor($company, $r['user']);
            $rows[] = $r + ['rate' => $rate, 'commission' => AmountService::roundForCompany($company, max(0, $r['base']) * $rate / 100)];
        }
        usort($rows, static fn ($a, $b) => $b['commission'] <=> $a['commission']);

        return $rows;
    }
}
