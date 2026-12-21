<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Demande d'approbation d'une action sensible (montant, remise, annulation) sur un document. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_approval_doc', columns: ['document_id', 'action', 'status'])]
class ApprovalRequest
{
    public const STATUS_LABELS = ['pending' => 'En attente', 'approved' => 'Approuvée', 'rejected' => 'Refusée', 'cancelled' => 'Annulée', 'expired' => 'Expirée'];

    public const STATUS_BADGES = ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger', 'cancelled' => 'muted', 'expired' => 'muted'];

    public const ACTION_LABELS = [
        'send' => 'Envoi du devis', 'confirm' => 'Confirmation', 'validate' => 'Validation', 'cancel' => 'Annulation',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?CommercialDocument $document = null;

    /** send | confirm | validate | cancel */
    #[ORM\Column(length: 20)]
    public string $action = 'validate';

    /** Motifs de la demande (règles déclenchées). @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public array $reasons = [];

    /** Total du document au moment de la demande : une modification ultérieure invalide l'approbation. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    /** Justification fournie par le demandeur (ex. motif d'annulation). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $justification = null;

    #[ORM\Column(length: 12)]
    public string $status = 'pending';

    /** Une approbation ne sert qu'une fois. */
    #[ORM\Column(options: ['default' => false])]
    public bool $consumed = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $requestedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $decidedBy = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $decisionNote = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'muted';
    }

    public function getActionLabel(): string
    {
        return self::ACTION_LABELS[$this->action] ?? $this->action;
    }
}
