<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Objectif de chiffre d'affaires HT d'un mois, pour la société (commercial vide) ou pour un commercial. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_sales_target', columns: ['company_id', 'year', 'month', 'owner_id'])]
class SalesTarget
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?User $owner = null;

    #[ORM\Column(type: 'smallint')]
    public int $year = 0;

    #[ORM\Column(type: 'smallint')]
    public int $month = 0;

    #[ORM\Column(type: 'decimal', precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $amount = '0.000';
}
