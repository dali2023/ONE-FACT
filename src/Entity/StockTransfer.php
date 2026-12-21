<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Transfert inter-dépôts à statuts (demandé → validé → préparé → expédié → reçu → clôturé). */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_stock_transfer_ref', columns: ['company_id', 'reference'])]
class StockTransfer
{
    public const STATUS_LABELS = [
        'draft' => 'Brouillon',
        'requested' => 'Demandé',
        'validated' => 'Validé',
        'prepared' => 'Préparé',
        'shipped' => 'Expédié',
        'partially_received' => 'Reçu partiellement',
        'received' => 'Reçu',
        'closed' => 'Clôturé',
        'cancelled' => 'Annulé',
    ];

    public const STATUS_BADGES = [
        'draft' => 'muted', 'requested' => 'info', 'validated' => 'primary', 'prepared' => 'violet',
        'shipped' => 'warning', 'partially_received' => 'warning', 'received' => 'success', 'closed' => 'neutral', 'cancelled' => 'danger',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $reference = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Warehouse $fromWarehouse = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Warehouse $toWarehouse = null;

    #[ORM\Column(length: 25)]
    public string $status = 'draft';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $closeNote = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $validatedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $shippedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $closedAt = null;

    /** @var Collection<int, StockTransferLine> */
    #[ORM\OneToMany(mappedBy: 'transfer', targetEntity: StockTransferLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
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

    /** Quantité encore en transit (expédiée, non reçue, non perdue). */
    public function getInTransit(): float
    {
        $total = 0.0;
        foreach ($this->lines as $line) {
            $total += $line->getInTransit();
        }

        return round($total, 3);
    }
}
