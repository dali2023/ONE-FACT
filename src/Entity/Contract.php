<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Contrat de facturation périodique (abonnement, maintenance, loyer…). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_contract_next', columns: ['company_id', 'active', 'next_invoice_date'])]
class Contract
{
    public const FREQUENCIES = ['monthly' => 'Mensuelle', 'quarterly' => 'Trimestrielle', 'semiannual' => 'Semestrielle', 'yearly' => 'Annuelle'];

    public const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'yearly' => 12];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public ?ThirdParty $customer = null;

    #[ORM\Column(length: 40)]
    public string $number = '';

    #[ORM\Column(length: 160)]
    public string $title = '';

    #[ORM\Column(length: 12)]
    public string $frequency = 'monthly';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $startDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $endDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $nextInvoiceDate;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    /** Délai de règlement des factures générées (jours). */
    #[ORM\Column(options: ['default' => 30])]
    public int $paymentTerms = 30;

    /** Valide automatiquement la facture générée (sinon brouillon à vérifier). */
    #[ORM\Column(options: ['default' => false])]
    public bool $autoValidate = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastInvoicedAt = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $invoicesGenerated = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, ContractLine> */
    #[ORM\OneToMany(targetEntity: ContractLine::class, mappedBy: 'contract', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    public function __construct()
    {
        $today = new \DateTimeImmutable('today');
        $this->startDate = $today;
        $this->nextInvoiceDate = $today;
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
    }

    public function getFrequencyLabel(): string
    {
        return self::FREQUENCIES[$this->frequency] ?? $this->frequency;
    }

    public function isExpired(?\DateTimeImmutable $on = null): bool
    {
        return $this->endDate !== null && $this->nextInvoiceDate > $this->endDate;
    }

    public function getPeriodTotalHt(): float
    {
        $t = 0.0;
        foreach ($this->lines as $l) {
            $t += (float) $l->quantity * (float) $l->unitPrice * (1 - (float) $l->discountPercent / 100);
        }

        return round($t, 2);
    }
}
