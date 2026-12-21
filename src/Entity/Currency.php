<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Devise utilisable sur les documents ; le taux est exprimé en devise de la société pour 1 unité de la devise. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_currency_company_code', columns: ['company_id', 'code'])]
class Currency
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 3)]
    public string $code = '';

    #[ORM\Column(length: 60)]
    public string $name = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 16, scale: 8, options: ['default' => '1.00000000'])]
    public string $rate = '1.00000000';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $rateDate = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;
}
