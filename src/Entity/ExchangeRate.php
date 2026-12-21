<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Historique des taux de change (un taux par devise et par date d'effet). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_rate_lookup', columns: ['company_id', 'code', 'effective_date'])]
class ExchangeRate
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 3)]
    public string $code = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 16, scale: 8)]
    public string $rate = '1.00000000';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $effectiveDate;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->effectiveDate = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
    }
}
