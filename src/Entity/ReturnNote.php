<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Bon de retour : retour client (vers le stock / quarantaine / rebut) ou retour fournisseur (sortie de stock). */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_return_note_ref', columns: ['company_id', 'reference'])]
class ReturnNote
{
    public const KINDS = ['customer' => 'Retour client', 'supplier' => 'Retour fournisseur'];

    public const STATUS_LABELS = ['draft' => 'Brouillon', 'validated' => 'Validé', 'cancelled' => 'Annulé'];

    public const STATUS_BADGES = ['draft' => 'muted', 'validated' => 'success', 'cancelled' => 'danger'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $reference = '';

    /** customer | supplier */
    #[ORM\Column(length: 12)]
    public string $kind = 'customer';

    #[ORM\Column(length: 12)]
    public string $status = 'draft';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ThirdParty $thirdParty = null;

    /** Livraison / facture (retour client) ou réception / commande (retour fournisseur). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $sourceDocument = null;

    /** Dépôt de remise en stock (client) ou de sortie (fournisseur). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Warehouse $warehouse = null;

    /** Dépôt de quarantaine pour les lignes mises en quarantaine. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Warehouse $quarantineWarehouse = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;

    /** Avoir (retour client) ou avoir à recevoir du fournisseur : document généré. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $creditNote = null;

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

    /** @var Collection<int, ReturnNoteLine> */
    #[ORM\OneToMany(mappedBy: 'returnNote', targetEntity: ReturnNoteLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
    }

    public function getKindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'muted';
    }

    public function getTotalValue(): float
    {
        $t = 0.0;
        foreach ($this->lines as $l) {
            $t += (float) $l->quantity * (float) $l->unitPrice;
        }

        return round($t, 2);
    }
}
