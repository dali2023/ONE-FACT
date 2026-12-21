<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_stock_product_warehouse_variant', columns: ['product_id', 'warehouse_id', 'variant_id'])]
class StockLevel
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** Verrou optimiste : un flush concurrent sur la même ligne de stock est rejeté. */
    #[ORM\Version, ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $reserved = '0.000';

    /** Quantité bloquée ou en quarantaine (non disponible à la vente). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $blocked = '0.000';

    public function getAvailable(): float
    {
        return round((float) $this->quantity - (float) $this->reserved - (float) $this->blocked, 3);
    }

    public function getQuantityFloat(): float
    {
        return (float) $this->quantity;
    }

    public function getReservedFloat(): float
    {
        return (float) $this->reserved;
    }
}
