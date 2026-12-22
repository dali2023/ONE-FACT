<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Promesse de paiement d'un client sur une facture. */
#[ORM\Entity]
class PaymentPromise
{
    public const STATUSES = ['pending' => 'En attente', 'kept' => 'Tenue', 'broken' => 'Non tenue'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?CommercialDocument $invoice = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public ?\DateTimeImmutable $promisedDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column(length: 20)]
    public string $status = 'pending';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
