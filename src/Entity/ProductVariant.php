<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_variant_product_sku', columns: ['product_id', 'sku'])]
class ProductVariant
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne(inversedBy: 'variants')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\Column(length: 60)]
    public string $sku = '';

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $name = null;

    /** Attributs de la variante, ex. {"Taille": "L", "Couleur": "Rouge"}. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $attributes = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $barcode = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $salePrice = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $purchaseCost = null;

    #[ORM\Column]
    public bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getAttributesLabel(): string
    {
        $parts = [];
        foreach ((array) ($this->attributes ?? []) as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parts[] = is_string($key) ? $key.' : '.$value : (string) $value;
        }

        return implode(' · ', $parts);
    }

    public function getLabel(): string
    {
        if ($this->name !== null && trim($this->name) !== '') {
            return $this->name;
        }
        $attrs = $this->getAttributesLabel();

        return $attrs !== '' ? $attrs : $this->sku;
    }

    public function getSalePriceFor(?Product $product = null): float
    {
        if ($this->salePrice !== null) {
            return (float) $this->salePrice;
        }

        return (float) ($product?->salePrice ?? $this->product?->salePrice ?? 0);
    }

    public function getPurchaseCostFor(?Product $product = null): float
    {
        if ($this->purchaseCost !== null) {
            return (float) $this->purchaseCost;
        }

        return (float) ($product?->purchaseCost ?? $this->product?->purchaseCost ?? 0);
    }
}
