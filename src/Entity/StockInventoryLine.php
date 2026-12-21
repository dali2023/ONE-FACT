<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class StockInventoryLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?StockInventory $inventory = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    /** Stock théorique figé à l'ouverture de l'inventaire. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $theoretical = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $count1 = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $count2 = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $needsRecount = false;

    /** Coût unitaire figé pour la valorisation de l'écart. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $unitCost = '0.000';

    public function getFinal(): ?float
    {
        if ($this->count2 !== null) {
            return (float) $this->count2;
        }

        return $this->count1 !== null ? (float) $this->count1 : null;
    }

    public function getGap(): ?float
    {
        $final = $this->getFinal();

        return $final === null ? null : round($final - (float) $this->theoretical, 3);
    }

    public function getLabel(): string
    {
        return ($this->product?->name ?? '').($this->variant ? ' — '.$this->variant->getLabel() : '');
    }
}
