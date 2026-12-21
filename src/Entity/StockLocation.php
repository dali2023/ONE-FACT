<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Emplacement de stockage (allée, rayon, étagère, bac) au sein d'un dépôt. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_location_warehouse_code', columns: ['warehouse_id', 'code'])]
class StockLocation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(length: 40)]
    public string $code = '';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $name = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;
}
