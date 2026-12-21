<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Blocage / quarantaine d'une quantité de stock (qualité, litige, rappel…), levé ou mis au rebut ensuite. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_hold_state', columns: ['company_id', 'state'])]
class StockHold
{
    public const KINDS = ['quarantine' => 'Quarantaine', 'blocked' => 'Bloqué'];
    public const STATES = ['active' => 'Actif', 'released' => 'Libéré', 'scrapped' => 'Mis au rebut'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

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

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?StockLot $lot = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    #[ORM\Column(length: 12)]
    public string $kind = 'quarantine';

    #[ORM\Column(length: 12, options: ['default' => 'active'])]
    public string $state = 'active';

    #[ORM\Column(length: 255)]
    public string $reason = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $resolutionNote = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $resolvedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
