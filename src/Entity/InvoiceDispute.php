<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Litige client sur une facture : suspend les relances automatiques tant qu'il est ouvert. */
#[ORM\Entity]
class InvoiceDispute
{
    public const STATUSES = ['open' => 'Ouvert', 'resolved' => 'Résolu', 'rejected' => 'Rejeté'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?CommercialDocument $invoice = null;

    #[ORM\Column(length: 255)]
    public string $reason = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column(length: 20)]
    public string $status = 'open';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $resolution = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $openedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $closedAt = null;

    public function __construct()
    {
        $this->openedAt = new \DateTimeImmutable();
    }
}
