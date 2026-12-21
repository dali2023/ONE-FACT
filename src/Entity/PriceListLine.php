<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Ligne de liste de prix : prix fixe HT ou remise %, à partir d'une quantité minimale. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_price_list_line', columns: ['price_list_id', 'product_id', 'variant_id', 'min_quantity'])]
class PriceListLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?PriceList $priceList = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?ProductVariant $variant = null;

    /** Palier : la ligne s'applique dès cette quantité. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '1.000'])]
    public string $minQuantity = '1.000';

    /** Prix unitaire HT fixe (prioritaire sur la remise). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $price = null;

    /** Remise en % sur le prix de vente standard (si pas de prix fixe). */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, nullable: true)]
    public ?string $discountPercent = null;

    /** Prix net pour un prix de base donné. */
    public function netPrice(float $base): float
    {
        if ($this->price !== null) {
            return (float) $this->price;
        }

        return $base * (1 - (float) ($this->discountPercent ?? 0) / 100);
    }
}
