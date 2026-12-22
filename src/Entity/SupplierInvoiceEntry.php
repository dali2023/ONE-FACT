<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Journal des mouvements d'une facture fournisseur : règlements, annulations de règlement et avoirs, datés et tracés. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_sinv_entry_invoice', columns: ['invoice_id'])]
class SupplierInvoiceEntry
{
    public const KIND_PAYMENT = 'payment';
    public const KIND_REVERSAL = 'reversal';
    public const KIND_CREDIT = 'credit';
    public const KIND_LABELS = ['payment' => 'Règlement', 'reversal' => 'Règlement annulé', 'credit' => 'Avoir fournisseur'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?SupplierInvoice $invoice = null;

    #[ORM\Column(length: 12)]
    public string $kind = self::KIND_PAYMENT;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $date;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $reason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->date = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
    }
}
