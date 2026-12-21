<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Offre de prix d'un fournisseur pour un article (comparaison d'offres). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_offer_product', columns: ['company_id', 'product_id'])]
class SupplierOffer
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ThirdParty $supplier = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $unitPrice = '0.000';

    /** Quantité minimale pour bénéficier de ce prix. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '1.000'])]
    public string $minQuantity = '1.000';

    #[ORM\Column(options: ['default' => 0])]
    public int $leadTimeDays = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validUntil = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isValid(?\DateTimeImmutable $on = null): bool
    {
        return $this->validUntil === null || $this->validUntil >= ($on ?? new \DateTimeImmutable('today'));
    }
}
