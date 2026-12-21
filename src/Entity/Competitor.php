<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_competitor_company_name', columns: ['company_id', 'name'])]
class Competitor
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 160)]
    public string $name = '';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $strengths = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $weaknesses = null;
}
