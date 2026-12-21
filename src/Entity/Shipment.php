<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Bon de préparation et expédition d'une commande client (picking → colisage → expédition → livraison). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_shipment_status', columns: ['company_id', 'status'])]
class Shipment
{
    public const STATUSES = ['preparing' => 'En préparation', 'packed' => 'Colisé', 'shipped' => 'Expédié', 'delivered' => 'Livré', 'cancelled' => 'Annulé'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $number = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ?CommercialDocument $order = null;

    /** Bon de livraison généré à l'expédition. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $deliveryNote = null;

    #[ORM\Column(length: 12, options: ['default' => 'preparing'])]
    public string $status = 'preparing';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Carrier $carrier = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $trackingNumber = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $shippedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;

    /** Preuve de livraison : signataire, commentaire et fichier (photo/scan). */
    #[ORM\Column(length: 120, nullable: true)]
    public ?string $signedBy = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $proofNote = null;

    #[ORM\Column(length: 160, nullable: true)]
    public ?string $proofFile = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, ShipmentLine> */
    #[ORM\OneToMany(targetEntity: ShipmentLine::class, mappedBy: 'shipment', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    /** @var Collection<int, ShipmentPackage> */
    #[ORM\OneToMany(targetEntity: ShipmentPackage::class, mappedBy: 'shipment', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $packages;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
        $this->packages = new ArrayCollection();
    }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['preparing', 'packed'], true);
    }

    public function getTotalWeight(): float
    {
        $w = 0.0;
        foreach ($this->packages as $p) {
            $w += (float) $p->weightKg;
        }

        return round($w, 3);
    }
}
