<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class PriceRule
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 140)]
    public string $name = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $category = null;

    public const KINDS = ['item' => 'Article / catégorie (remise de volume possible)', 'basket' => 'Remise panier (montant du document)'];

    #[ORM\Column(length: 10, options: ['default' => 'item'])]
    public string $kind = 'item';

    /** Quantité minimale sur la ligne pour que la remise s'applique (remise de volume). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '1.000'])]
    public string $minQuantity = '1.000';

    /** Montant HT minimal du document pour une remise panier. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $minBasket = '0.000';

    /** Cumulable avec les autres remises (sinon la meilleure remise non cumulable l'emporte). */
    #[ORM\Column(options: ['default' => false])]
    public bool $stackable = false;

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $discountPercent = '0.00';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $endDate = null;

    #[ORM\Column]
    public bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isCurrentlyActive(?\DateTimeImmutable $date = null): bool
    {
        if (!$this->active) {
            return false;
        }
        $day = ($date ?? new \DateTimeImmutable())->setTime(0, 0);
        if ($this->startDate && $day < $this->startDate->setTime(0, 0)) {
            return false;
        }
        if ($this->endDate && $day > $this->endDate->setTime(0, 0)) {
            return false;
        }

        return true;
    }
}
