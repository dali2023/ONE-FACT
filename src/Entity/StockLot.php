<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_lot_expiry', columns: ['company_id', 'expiry_date'])]
class StockLot
{
    public const TRACKING_LABELS = [
        'none' => 'Aucun suivi',
        'lot' => 'Suivi par lot',
        'serial' => 'Suivi par numéro de série',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** Verrou optimiste : un flush concurrent sur la même ligne de stock est rejeté. */
    #[ORM\Version, ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(length: 60)]
    public string $lotNumber = '';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $expiryDate = null;

    /** Quantité restante dans ce lot. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    /** Part du lot bloquée / en quarantaine (non consommable). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $blocked = '0.000';

    public function getFreeQuantity(): float
    {
        return round((float) $this->quantity - (float) $this->blocked, 3);
    }

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $initialQuantity = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $unitCost = '0.000';

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $sourceType = null;

    #[ORM\Column(nullable: true)]
    public ?int $sourceId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->receivedAt = new \DateTimeImmutable();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getQuantityFloat(): float
    {
        return (float) $this->quantity;
    }

    public function getValue(): float
    {
        return round((float) $this->quantity * (float) $this->unitCost, 2);
    }

    public function getDaysToExpiry(?\DateTimeImmutable $today = null): ?int
    {
        if (!$this->expiryDate) {
            return null;
        }
        $today ??= new \DateTimeImmutable('today');

        return (int) $today->diff($this->expiryDate)->format('%r%a');
    }

    public function isExpired(?\DateTimeImmutable $today = null): bool
    {
        $days = $this->getDaysToExpiry($today);

        return $days !== null && $days < 0;
    }

    public function isExpiringSoon(int $thresholdDays = 30, ?\DateTimeImmutable $today = null): bool
    {
        $days = $this->getDaysToExpiry($today);

        return $days !== null && $days >= 0 && $days <= $thresholdDays;
    }

    public function getStatusLabel(?\DateTimeImmutable $today = null): string
    {
        if ($this->getQuantityFloat() <= 0.0005) {
            return 'Épuisé';
        }
        if ($this->isExpired($today)) {
            return 'Périmé';
        }
        if ($this->isExpiringSoon(30, $today)) {
            return 'Péremption proche';
        }

        return 'Disponible';
    }
}
