<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Code-barres supplémentaire d'un article, éventuellement lié à un conditionnement (carton de N unités). */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_barcode_company_code', columns: ['company_id', 'code'])]
class ProductBarcode
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne(inversedBy: 'barcodes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\Column(length: 64)]
    public string $code = '';

    /** Libellé du conditionnement (ex. « Carton de 12 »), vide pour l'unité. */
    #[ORM\Column(length: 80, nullable: true)]
    public ?string $packaging = null;

    /** Nombre d'unités de base contenues dans le conditionnement scanné. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '1.000'])]
    public string $unitsPerPack = '1.000';
}
