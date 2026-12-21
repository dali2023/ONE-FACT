<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Demande d'achat : besoin interne ou proposition de réapprovisionnement, approuvée puis convertie en commandes fournisseurs. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_purchase_request_ref', columns: ['company_id', 'reference'])]
class PurchaseRequest
{
    public const STATUS_LABELS = [
        'draft' => 'Brouillon',
        'submitted' => 'Soumise',
        'approved' => 'Approuvée',
        'rejected' => 'Refusée',
        'converted' => 'Convertie en commande(s)',
        'cancelled' => 'Annulée',
    ];

    public const STATUS_BADGES = ['draft' => 'muted', 'submitted' => 'info', 'approved' => 'success', 'rejected' => 'danger', 'converted' => 'neutral', 'cancelled' => 'danger'];

    public const SOURCES = ['manual' => 'Saisie manuelle', 'replenishment' => 'Réapprovisionnement'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $reference = '';

    #[ORM\Column(length: 20)]
    public string $status = 'draft';

    #[ORM\Column(length: 20)]
    public string $source = 'manual';

    /** Dépôt de livraison souhaité. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Warehouse $warehouse = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $neededBy = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $decisionNote = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $requestedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    /** @var Collection<int, PurchaseRequestLine> */
    #[ORM\OneToMany(mappedBy: 'request', targetEntity: PurchaseRequestLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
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

    public function getEstimatedTotal(): float
    {
        $t = 0.0;
        foreach ($this->lines as $l) {
            $t += (float) $l->quantity * (float) $l->estimatedCost;
        }

        return round($t, 2);
    }

    /** @return list<CommercialDocument> commandes fournisseurs générées */
    public function getOrders(): array
    {
        $out = [];
        foreach ($this->lines as $l) {
            if ($l->purchaseOrder) {
                $out[$l->purchaseOrder->id] = $l->purchaseOrder;
            }
        }

        return array_values($out);
    }
}
