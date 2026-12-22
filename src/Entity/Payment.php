<?php

namespace App\Entity;

use App\Service\AmountService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_payment_number_company', columns: ['company_id', 'number'])]
class Payment
{
    public const METHODS = [
        'virement' => 'Virement',
        'cheque' => 'Chèque',
        'especes' => 'Espèces',
        'carte' => 'Carte bancaire',
        'prelevement' => 'Prélèvement',
        'traite' => 'Traite / LCR',
        'fidelite' => 'Points de fidélité',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 40)]
    public string $number = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $date;

    #[ORM\Column(length: 30)]
    public string $method = 'virement';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CashSession $cashSession = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?BankAccount $bankAccount = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    public const STATUS_LABELS = [
        'posted' => 'Comptabilisé',
        'cancelled' => 'Annulé',
        'refunded' => 'Remboursé',
    ];

    #[ORM\Column(length: 20, options: ['default' => 'posted'])]
    public string $status = 'posted';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $cancelledBy = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $cancelReason = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $refundedAmount = '0.000';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $refundReason = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $refundedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $refundedBy = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $reconciled = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $reconciledAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $reconciledBy = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $bankReference = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, PaymentAllocation> */
    #[ORM\OneToMany(targetEntity: PaymentAllocation::class, mappedBy: 'payment', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $allocations;

    public function __construct()
    {
        $this->allocations = new ArrayCollection();
        $this->date = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function addAllocation(PaymentAllocation $allocation): self
    {
        if (!$this->allocations->contains($allocation)) {
            $this->allocations->add($allocation);
            $allocation->payment = $this;
        }

        return $this;
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isPosted(): bool
    {
        return in_array($this->status, ['posted', 'refunded'], true);
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** Montant net encaissé après remboursements. */
    public function getNetAmount(): float
    {
        return AmountService::roundForCompany($this->company, max(0, (float) $this->amount - (float) $this->refundedAmount));
    }

    public function getRefundedAmountFloat(): float
    {
        return AmountService::roundForCompany($this->company, (float) $this->refundedAmount);
    }

    public function getAllocatedAmount(): float
    {
        if ($this->isCancelled()) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($this->allocations as $allocation) {
            $sum += (float) $allocation->amount;
        }

        return AmountService::roundForCompany($this->company, $sum);
    }

    public function getUnallocatedAmount(): float
    {
        if ($this->isCancelled()) {
            return 0.0;
        }

        return AmountService::roundForCompany($this->company, max(0, $this->getNetAmount() - $this->getAllocatedAmount()));
    }

    public function getMethodLabel(): string
    {
        return self::METHODS[$this->method] ?? $this->method;
    }
}
