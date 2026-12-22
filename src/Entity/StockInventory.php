<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Session d'inventaire (complet, par famille ou sélection) avec comptage, double comptage et validation. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_stock_inventory_ref', columns: ['company_id', 'reference'])]
class StockInventory
{
    public const STATUS_LABELS = [
        'counting' => 'Comptage en cours',
        'recount' => 'Double comptage',
        'review' => 'À valider',
        'validated' => 'Validé',
        'cancelled' => 'Annulé',
    ];

    public const STATUS_BADGES = ['counting' => 'info', 'recount' => 'warning', 'review' => 'violet', 'validated' => 'success', 'cancelled' => 'danger'];

    public const SCOPES = ['full' => 'Inventaire complet du dépôt', 'category' => 'Par famille / catégorie', 'selection' => 'Sélection d’articles (tournant)'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $reference = '';

    #[ORM\Column(length: 160)]
    public string $name = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(length: 20)]
    public string $scope = 'full';

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $category = null;

    #[ORM\Column(length: 20)]
    public string $status = 'counting';

    /** Comptage en aveugle : le stock théorique est masqué aux compteurs. */
    #[ORM\Column(options: ['default' => false])]
    public bool $blind = false;

    /** Gel des mouvements du dépôt pendant l'inventaire. */
    #[ORM\Column(name: '`freeze`', options: ['default' => false])]
    public bool $freeze = false;

    /** Écart relatif (%) au-delà duquel un second comptage est exigé. */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '10.00'])]
    public string $recountThreshold = '10.00';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $validatedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validatedAt = null;

    /** Valeur (coût) de l'écart total à la validation. */
    #[ORM\Column(type: Types::DECIMAL, precision: 16, scale: 3, nullable: true)]
    public ?string $gapValue = null;

    /** @var Collection<int, StockInventoryLine> */
    #[ORM\OneToMany(mappedBy: 'inventory', targetEntity: StockInventoryLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'muted';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['counting', 'recount', 'review'], true);
    }
}
