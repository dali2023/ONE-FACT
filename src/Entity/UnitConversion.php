<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Conversion d'unités : 1 unité « from » = factor unités « to » (globale ou propre à un article). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_unitconv_lookup', columns: ['company_id', 'from_unit', 'to_unit'])]
class UnitConversion
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\Column(length: 20)]
    public string $fromUnit = '';

    #[ORM\Column(length: 20)]
    public string $toUnit = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 16, scale: 6)]
    public string $factor = '1.000000';
}
