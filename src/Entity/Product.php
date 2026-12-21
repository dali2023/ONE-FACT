<?php

namespace App\Entity;

use App\Service\AmountService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_product_sku_company', columns: ['company_id', 'sku'])]
class Product
{
    public const TYPES = [
        'stockable' => 'Article stockable',
        'service' => 'Service / prestation',
    ];

    public const VALUATION_METHODS = [
        'standard' => 'Coût standard (prix d’achat)',
        'fifo' => 'FIFO (premier entré, premier sorti)',
        'cump' => 'CUMP (coût unitaire moyen pondéré)',
    ];

    public const TRACKING_MODES = [
        'none' => 'Aucun suivi',
        'lot' => 'Suivi par lot (péremption)',
        'serial' => 'Suivi par numéro de série',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $sku = '';

    #[ORM\Column(length: 200)]
    public string $name = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $category = null;

    /** stockable | service */
    #[ORM\Column(length: 20)]
    public string $type = 'stockable';

    #[ORM\Column(length: 20)]
    public string $unit = 'u';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $purchaseCost = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $salePrice = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $taxRate = '20.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $minStock = '0.000';

    /** Niveau cible de réapprovisionnement (0 = non défini : 2 × seuil minimum). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $maxStock = '0.000';

    /** Quantité minimale / multiple de commande fournisseur (0 = aucun). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $orderMultiple = '0.000';

    /** Délai d'approvisionnement fournisseur en jours. */
    #[ORM\Column(options: ['default' => 0])]
    public int $leadTimeDays = 0;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $barcode = null;

    #[ORM\Column(nullable: true)]
    public ?int $supplierId = null;

    /** standard | fifo | cump */
    #[ORM\Column(length: 20, options: ['default' => 'standard'])]
    public string $valuationMethod = 'standard';

    /** Coût moyen pondéré (CUMP) recalculé à chaque entrée. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $avgCost = '0.000';

    /** none | lot | serial */
    #[ORM\Column(length: 20, options: ['default' => 'none'])]
    public string $tracking = 'none';

    #[ORM\Column(options: ['default' => false])]
    public bool $hasVariants = false;

    /** @var list<string>|null Noms des attributs de variantes, ex. ["Taille", "Couleur"]. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $variantAttributes = null;

    #[ORM\Column]
    public bool $active = true;

    /** @var Collection<int, ProductVariant> */
    #[ORM\OneToMany(targetEntity: ProductVariant::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $variants;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Brand $brand = null;

    /** @var Collection<int, ProductBarcode> */
    #[ORM\OneToMany(targetEntity: ProductBarcode::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $barcodes;

    /** @var Collection<int, ProductTranslation> */
    #[ORM\OneToMany(targetEntity: ProductTranslation::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $translations;

    /** Désignation dans la langue demandée (repli : désignation par défaut). */
    public function nameIn(?string $locale): string
    {
        foreach ($this->translations as $t) {
            if ($t->locale === $locale && $t->name !== '') {
                return $t->name;
            }
        }

        return $this->name;
    }

    /** Composants si l'article est un kit (article non stockable vendu en pack, composants sortis du stock). @var Collection<int, ProductComponent> */
    #[ORM\OneToMany(targetEntity: ProductComponent::class, mappedBy: 'kit', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $components;

    public function isKit(): bool
    {
        return !$this->components->isEmpty();
    }

    /** Articles équivalents / de substitution (relation symétrique gérée par addEquivalent). @var Collection<int, Product> */
    #[ORM\ManyToMany(targetEntity: self::class)]
    #[ORM\JoinTable(name: 'product_equivalent')]
    public Collection $equivalents;

    public function addEquivalent(self $other): void
    {
        if ($other === $this || $this->equivalents->contains($other)) {
            return;
        }
        $this->equivalents->add($other);
        if (!$other->equivalents->contains($this)) {
            $other->equivalents->add($this);
        }
    }

    public function removeEquivalent(self $other): void
    {
        $this->equivalents->removeElement($other);
        $other->equivalents->removeElement($this);
    }

    public function __construct()
    {
        $this->equivalents = new ArrayCollection();
        $this->components = new ArrayCollection();
        $this->barcodes = new ArrayCollection();
        $this->translations = new ArrayCollection();
        $this->variants = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isStockable(): bool
    {
        return $this->type === 'stockable';
    }

    public function usesLots(): bool
    {
        return $this->tracking !== 'none';
    }

    public function getValuationLabel(): string
    {
        return self::VALUATION_METHODS[$this->valuationMethod] ?? $this->valuationMethod;
    }

    public function getTrackingLabel(): string
    {
        return self::TRACKING_MODES[$this->tracking] ?? $this->tracking;
    }

    /** Coût de valorisation du stock : CUMP/FIFO utilisent le coût moyen, standard le prix d'achat. */
    public function getValuationCost(): float
    {
        if (in_array($this->valuationMethod, ['fifo', 'cump'], true) && (float) $this->avgCost > 0) {
            return (float) $this->avgCost;
        }

        return (float) $this->purchaseCost;
    }

    public function getAvgCost(): float
    {
        return (float) $this->avgCost;
    }

    public function addVariant(ProductVariant $variant): self
    {
        if (!$this->variants->contains($variant)) {
            $this->variants->add($variant);
            $variant->product = $this;
            $variant->company = $this->company;
        }

        return $this;
    }

    public function removeVariant(ProductVariant $variant): self
    {
        $this->variants->removeElement($variant);

        return $this;
    }

    public function getActiveVariants(): array
    {
        return array_values(array_filter($this->variants->toArray(), fn (ProductVariant $v) => $v->active));
    }

    /** Prix de vente public TTC calculé avec le taux de TVA de l'article. */
    public function getSalePriceTtc(): float
    {
        return AmountService::roundForCompany($this->company, (float) $this->salePrice * (1 + (float) $this->taxRate / 100));
    }

    /** Prix de vente TTC pour un prix HT donné (tarif résolu, remises…). */
    public function getPriceTtc(float $priceHt): float
    {
        return AmountService::roundForCompany($this->company, $priceHt * (1 + (float) $this->taxRate / 100));
    }

    public function getMargin(): float
    {
        $price = (float) $this->salePrice;
        if ($price <= 0) {
            return 0.0;
        }

        return round((($price - (float) $this->purchaseCost) / $price) * 100, 1);
    }
}
