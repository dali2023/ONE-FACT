<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class StockMovement
{
    public const TYPE_LABELS = [
        'initial' => 'Stock initial',
        'receipt' => 'Réception fournisseur',
        'delivery' => 'Livraison client',
        'return' => 'Retour client',
        'return_supplier' => 'Retour fournisseur',
        'transfer_out' => 'Transfert sortant',
        'transfer_in' => 'Transfert entrant',
        'adjustment' => 'Ajustement d’inventaire',
        'scrap' => 'Casse / perte',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Warehouse $warehouse = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?StockLot $lot = null;

    #[ORM\Column(length: 30)]
    public string $type = 'adjustment';

    /** Quantité signée : positive en entrée, négative en sortie. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $unitCost = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $sourceType = null;

    #[ORM\Column(nullable: true)]
    public ?int $sourceId = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getTypeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }
}
