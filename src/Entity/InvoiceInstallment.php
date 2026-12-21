<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Échéance d'une facture (générée à la validation). Le règlement est imputé chronologiquement sur les échéances. */
#[ORM\Entity]
class InvoiceInstallment
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'installments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?CommercialDocument $invoice = null;

    #[ORM\Column]
    public int $position = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $dueDate;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $percent = '0.00';

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $label = null;

    /** Réglé (échéanciers fournisseurs : saisi manuellement ; les factures clients utilisent les affectations de règlements). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $paidAmount = '0.000';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $paymentReference = null;
}
