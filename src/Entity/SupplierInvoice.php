<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Facture fournisseur rapprochée (3 voies) de la commande et des réceptions. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_supplier_invoice_status', columns: ['company_id', 'status'])]
#[ORM\UniqueConstraint(name: 'uniq_supplier_invoice_ref', columns: ['company_id', 'supplier_id', 'supplier_reference'])]
class SupplierInvoice
{
    public const STATUS_LABELS = [
        'draft' => 'Brouillon', 'to_review' => 'Écart à arbitrer', 'approved' => 'Bonne à payer',
        'partially_paid' => 'Partiellement payée', 'paid' => 'Payée', 'cancelled' => 'Annulée',
    ];

    public const STATUS_BADGES = [
        'draft' => 'muted', 'to_review' => 'warning', 'approved' => 'info', 'partially_paid' => 'info', 'paid' => 'success', 'cancelled' => 'muted',
    ];

    public const MATCH_LABELS = ['not_checked' => 'Non rapprochée', 'no_order' => 'Sans commande', 'matched' => 'Conforme', 'discrepancy' => 'Écarts'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ?ThirdParty $supplier = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $purchaseOrder = null;

    /** Numéro interne (FF-AAAA-NNNN). */
    #[ORM\Column(length: 40)]
    public string $number = '';

    /** Numéro de la facture chez le fournisseur : unique par fournisseur (détection des doublons). */
    #[ORM\Column(length: 60)]
    public string $supplierReference = '';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $invoiceDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(length: 3)]
    public string $currency = 'EUR';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $subtotal = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $taxTotal = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $total = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $paidAmount = '0.000';

    /** Avoirs reçus du fournisseur, imputés sur cette facture. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $creditedAmount = '0.000';

    #[ORM\Column(length: 20)]
    public string $status = 'draft';

    #[ORM\Column(length: 16, options: ['default' => 'not_checked'])]
    public string $matchStatus = 'not_checked';

    /** @var list<array{line: int, level: string, message: string}> */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $matchReport = null;

    /** Motif de la dérogation accordée malgré des écarts de rapprochement. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $overrideReason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastPaymentAt = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $paymentReference = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $approvedBy = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $approvedAt = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, SupplierInvoiceLine> */
    #[ORM\OneToMany(targetEntity: SupplierInvoiceLine::class, mappedBy: 'invoice', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->invoiceDate = new \DateTimeImmutable('today');
        $this->lines = new ArrayCollection();
    }

    public function getBalance(): float
    {
        return max(0.0, round((float) $this->total - (float) $this->paidAmount - (float) $this->creditedAmount, 3));
    }

    /** Somme que le fournisseur doit nous rembourser (payé + avoirs au-delà du total de la facture). */
    public function getSupplierRefundDue(): float
    {
        return max(0.0, round((float) $this->paidAmount + (float) $this->creditedAmount - (float) $this->total, 3));
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'to_review'], true);
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'muted';
    }

    public function getMatchLabel(): string
    {
        return self::MATCH_LABELS[$this->matchStatus] ?? $this->matchStatus;
    }
}
