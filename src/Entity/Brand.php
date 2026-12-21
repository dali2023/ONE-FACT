<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Marque d'article. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_brand_company_name', columns: ['company_id', 'name'])]
class Brand
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;
}
