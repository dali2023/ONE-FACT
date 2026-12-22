<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_third_party_code_company', columns: ['company_id', 'code'])]
class ThirdParty
{
    public const TYPES = [
        'customer' => 'Client',
        'prospect' => 'Prospect',
        'supplier' => 'Fournisseur',
    ];

    public const STATUSES = [
        'active' => 'Actif',
        'prospect' => 'Prospect',
        'blocked' => 'Bloqué',
        'inactive' => 'Inactif',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $code = '';

    /** customer | prospect | supplier */
    #[ORM\Column(length: 20)]
    public string $type = 'customer';

    #[ORM\Column(length: 180)]
    public string $name = '';

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $legalForm = null;

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $address = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $country = 'France';

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $taxId = null;

    #[ORM\Column(length: 150, nullable: true)]
    public ?string $contactName = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $category = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $segment = null;

    #[ORM\Column(length: 20)]
    public string $status = 'active';

    #[ORM\Column]
    public int $paymentTerms = 30;

    /** Condition de règlement à échéances multiples par défaut (prioritaire sur le délai simple). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?PaymentTerm $paymentTermTemplate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $creditLimit = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $discountPercent = '0.00';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    /** Langue des documents (fr, en, ar) ; langue de la société si vide. */
    #[ORM\Column(length: 5, nullable: true)]
    public ?string $language = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $loyaltyPoints = 0;

    /** Devise de facturation par défaut (devise de la société si vide). */
    #[ORM\Column(length: 3, nullable: true)]
    public ?string $currency = null;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $source = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    /** @var \Doctrine\Common\Collections\Collection<int, ThirdPartyContact> */
    #[ORM\OneToMany(targetEntity: ThirdPartyContact::class, mappedBy: 'thirdParty', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public \Doctrine\Common\Collections\Collection $contacts;

    /** @var \Doctrine\Common\Collections\Collection<int, ThirdPartyAddress> */
    #[ORM\OneToMany(targetEntity: ThirdPartyAddress::class, mappedBy: 'thirdParty', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public \Doctrine\Common\Collections\Collection $addresses;

    public function __construct()
    {
        $this->contacts = new \Doctrine\Common\Collections\ArrayCollection();
        $this->addresses = new \Doctrine\Common\Collections\ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isCustomer(): bool
    {
        return in_array($this->type, ['customer', 'prospect'], true);
    }

    public function isSupplier(): bool
    {
        return $this->type === 'supplier';
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }
}
