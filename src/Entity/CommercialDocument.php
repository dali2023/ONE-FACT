<?php

namespace App\Entity;

use App\Service\AmountService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_document_number_company', columns: ['company_id', 'number'])]
#[ORM\Index(name: 'idx_document_type_status', columns: ['type', 'status'])]
#[ORM\Index(name: 'idx_document_imputed_invoice', columns: ['imputed_invoice_id'])]
class CommercialDocument
{
    public const TYPE_LABELS = [
        'quote' => 'Devis',
        'order' => 'Commande client',
        'delivery' => 'Bon de livraison',
        'invoice' => 'Facture',
        'credit_note' => 'Avoir',
        'purchase_order' => 'Commande fournisseur',
        'receipt' => 'Bon de réception',
    ];

    public const TYPE_LABELS_PLURAL = [
        'quote' => 'Devis',
        'order' => 'Commandes clients',
        'delivery' => 'Bons de livraison',
        'invoice' => 'Factures',
        'credit_note' => 'Avoirs',
        'purchase_order' => 'Commandes fournisseurs',
        'receipt' => 'Bons de réception',
    ];

    public const TYPE_PREFIXES = [
        'quote' => 'DEV',
        'order' => 'CMD',
        'delivery' => 'BL',
        'invoice' => 'FAC',
        'credit_note' => 'AV',
        'purchase_order' => 'BCF',
        'receipt' => 'BR',
    ];

    public const TYPE_ICONS = [
        'quote' => 'file-text',
        'order' => 'clipboard-list',
        'delivery' => 'truck',
        'invoice' => 'receipt-text',
        'credit_note' => 'file-minus',
        'purchase_order' => 'shopping-bag',
        'receipt' => 'package-check',
    ];

    public const STATUS_LABELS = [
        'draft' => 'Brouillon',
        'sent' => 'Envoyé',
        'accepted' => 'Accepté',
        'refused' => 'Refusé',
        'converted' => 'Converti',
        'confirmed' => 'Confirmé',
        'partially_delivered' => 'Partiellement livré',
        'delivered' => 'Livré',
        'validated' => 'Validé',
        'partially_received' => 'Partiellement reçu',
        'received' => 'Reçu',
        'partially_paid' => 'Partiellement payée',
        'paid' => 'Payée',
        'cancelled' => 'Annulé',
        'expired' => 'Expiré',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** Numéro de facture pro forma délivré depuis un devis ou une commande (document non comptable). */
    #[ORM\Column(length: 40, nullable: true)]
    public ?string $proformaNumber = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $proformaIssuedAt = null;

    /** Contrat de facturation périodique à l'origine de cette facture. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Contract $contract = null;

    /** standard | deposit (facture d'acompte rattachée à une commande). */
    #[ORM\Column(length: 10, options: ['default' => 'standard'])]
    public string $invoiceKind = 'standard';

    /** Acomptes (TTC) déjà facturés, déduits du solde de la facture finale. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0'])]
    public string $depositsApplied = '0.000';

    /** @var list<int>|null identifiants des factures d'acompte déduites */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $appliedDeposits = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $type = 'quote';

    #[ORM\Column(length: 40)]
    public string $number = '';

    #[ORM\Column(length: 30)]
    public string $status = 'draft';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Warehouse $warehouse = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?self $parent = null;

    /** Facture sur laquelle cet avoir est imputé (facture d'origine ou facture regroupée). */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'imputed_invoice_id', nullable: true, onDelete: 'SET NULL')]
    public ?self $imputedInvoice = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $issueDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deliveryDate = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(length: 3)]
    public string $currency = 'EUR';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $subtotal = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $discountTotal = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $taxTotal = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $total = '0.000';

    #[ORM\Column(nullable: true)]
    public ?int $paymentTerms = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validatedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $cancelReason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CashSession $cashSession = null;

    /** Niveau de relance atteint (0 = aucune relance par niveau). */
    #[ORM\Column(options: ['default' => 0])]
    public int $reminderLevel = 0;

    /** Dernière relance e-mail envoyée pour cette facture. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $lastReminderAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    /** @var Collection<int, DocumentLine> */
    #[ORM\OneToMany(targetEntity: DocumentLine::class, mappedBy: 'document', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $lines;

    /** Condition de règlement à échéances multiples (sinon délai simple en jours). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?PaymentTerm $paymentTermTemplate = null;

    /** Escompte pour paiement anticipé (figé à la validation) : %, date limite, montant accordé. */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $earlyDiscountPercent = '0.00';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $earlyDiscountUntil = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $earlyDiscountAmount = '0.000';

    /** @var Collection<int, InvoiceInstallment> */
    #[ORM\OneToMany(mappedBy: 'invoice', targetEntity: InvoiceInstallment::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $installments;

    public function __construct()
    {
        $this->lines = new ArrayCollection();
        $this->installments = new ArrayCollection();
        $this->issueDate = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function addLine(DocumentLine $line): self
    {
        if (!$this->lines->contains($line)) {
            $this->lines->add($line);
            $line->document = $this;
        }

        return $this;
    }

    public function removeLine(DocumentLine $line): self
    {
        if ($this->lines->removeElement($line) && $line->document === $this) {
            $line->document = null;
        }

        return $this;
    }

    public function clearLines(): self
    {
        foreach ($this->lines as $line) {
            $line->document = null;
        }
        $this->lines->clear();

        return $this;
    }

    /** Taux de change figé sur la pièce (devise société pour 1 unité de la devise de la pièce) et total converti. */
    #[ORM\Column(type: Types::DECIMAL, precision: 16, scale: 8, options: ['default' => '1.00000000'])]
    public string $exchangeRate = '1.00000000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $totalBase = '0.000';

    public function getRate(): float
    {
        return (float) $this->exchangeRate > 0 ? (float) $this->exchangeRate : 1.0;
    }

    /** Remise panier appliquée aux lignes (% et libellé de la règle). */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $basketDiscount = '0.00';

    #[ORM\Column(length: 140, nullable: true)]
    public ?string $basketRuleName = null;

    public function recalculate(?int $decimals = null, ?string $mode = null): self
    {
        $decimals ??= AmountService::decimalsFor($this->company);
        $mode ??= AmountService::modeFor($this->company);

        $subtotal = 0.0;
        $discount = 0.0;
        $tax = 0.0;
        $total = 0.0;
        foreach ($this->lines as $line) {
            $line->calculate($decimals, $mode);
            $subtotal += (float) $line->totalHt;
            $discount += (float) $line->discountAmount;
            $tax += (float) $line->taxAmount;
            $total += (float) $line->totalTtc;
        }
        $this->subtotal = number_format(AmountService::round($subtotal, $decimals, $mode), $decimals, '.', '');
        $this->discountTotal = number_format(AmountService::round($discount, $decimals, $mode), $decimals, '.', '');
        $this->taxTotal = number_format(AmountService::round($tax, $decimals, $mode), $decimals, '.', '');
        $this->total = number_format(AmountService::round($total, $decimals, $mode), $decimals, '.', '');
        $this->totalBase = number_format(AmountService::round((float) $this->total * $this->getRate(), $decimals, $mode), max(2, $decimals), '.', '');
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getTypeLabel(): string
    {
        if ($this->type === 'invoice' && $this->invoiceKind === 'deposit') {
            return 'Facture d’acompte';
        }

        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    public function getTypeLabelPlural(): string
    {
        return self::TYPE_LABELS_PLURAL[$this->type] ?? $this->type;
    }

    public function getStatusLabel(): string
    {
        if ($this->type === 'invoice' && $this->status === 'validated') {
            return 'À encaisser';
        }
        if ($this->type === 'quote' && $this->status === 'validated') {
            return 'Accepté';
        }
        if ($this->type === 'credit_note' && $this->status === 'validated') {
            return 'Validé';
        }

        return self::STATUS_LABELS[$this->status] ?? ucfirst($this->status);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isSales(): bool
    {
        return in_array($this->type, ['quote', 'order', 'delivery', 'invoice', 'credit_note'], true);
    }

    public function isPurchase(): bool
    {
        return in_array($this->type, ['purchase_order', 'receipt'], true);
    }

    public function isInvoice(): bool
    {
        return $this->type === 'invoice';
    }

    public function getTotalFloat(): float
    {
        return (float) $this->total;
    }

    public function getSubtotalFloat(): float
    {
        return (float) $this->subtotal;
    }

    public function getTaxTotalFloat(): float
    {
        return (float) $this->taxTotal;
    }
}
