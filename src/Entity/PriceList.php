<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Liste de prix de vente : applicable à tous, à une catégorie/segment de clients ou à un client,
 * sur une période, avec prix par quantité (paliers) et par variante.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_price_list_code', columns: ['company_id', 'code'])]
class PriceList
{
    public const SCOPES = [
        'all' => 'Tous les clients',
        'category' => 'Catégorie / segment de clients',
        'customer' => 'Client précis',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $code = '';

    #[ORM\Column(length: 140)]
    public string $name = '';

    /** all | category | customer */
    #[ORM\Column(length: 20)]
    public string $scope = 'all';

    /** Catégorie ou segment client ciblé (scope = category). */
    #[ORM\Column(length: 80, nullable: true)]
    public ?string $customerCategory = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    /** Plus le nombre est petit, plus la liste est prioritaire. */
    #[ORM\Column(options: ['default' => 100])]
    public int $priority = 100;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, PriceListLine> */
    #[ORM\OneToMany(mappedBy: 'priceList', targetEntity: PriceListLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $lines;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
    }

    public function isValidOn(\DateTimeImmutable $date): bool
    {
        $day = $date->setTime(0, 0);

        return $this->active
            && ($this->validFrom === null || $this->validFrom <= $day)
            && ($this->validTo === null || $this->validTo >= $day);
    }

    /** Une liste future (non encore valide) : « prix futurs » préparés à l'avance. */
    public function isFuture(\DateTimeImmutable $date): bool
    {
        return $this->active && $this->validFrom !== null && $this->validFrom > $date->setTime(0, 0);
    }

    public function appliesTo(?ThirdParty $thirdParty): bool
    {
        return match ($this->scope) {
            'all' => true,
            'customer' => $thirdParty !== null && $this->thirdParty?->id === $thirdParty->id,
            'category' => $thirdParty !== null && $this->customerCategory !== null
                && (mb_strtolower((string) $thirdParty->category) === mb_strtolower($this->customerCategory)
                    || mb_strtolower((string) $thirdParty->segment) === mb_strtolower($this->customerCategory)),
            default => false,
        };
    }
}
