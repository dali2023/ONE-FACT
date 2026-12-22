<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Session de caisse (ouverture avec fond de caisse, clôture avec comptage). */
#[ORM\Entity]
class CashSession
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Warehouse $warehouse = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $openedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $openedAt;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $openingFloat = '0.000';

    #[ORM\Column(length: 10)]
    public string $status = 'open';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $countedCash = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    public ?string $expectedCash = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;

    public function __construct()
    {
        $this->openedAt = new \DateTimeImmutable();
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function getVariance(): ?float
    {
        return $this->countedCash === null ? null : \App\Service\AmountService::roundForCompany($this->company, (float) $this->countedCash - (float) $this->expectedCash);
    }
}
