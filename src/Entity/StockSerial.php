<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Numéro de série individuel : un exemplaire physique, suivi de la réception à la livraison. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_serial_product', columns: ['product_id', 'serial_number'])]
#[ORM\Index(name: 'idx_serial_company', columns: ['company_id', 'serial_number'])]
class StockSerial
{
    public const STATUSES = ['in_stock' => 'En stock', 'sold' => 'Livré', 'out' => 'Sorti'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Warehouse $warehouse = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?StockLot $lot = null;

    #[ORM\Column(length: 80)]
    public string $serialNumber = '';

    #[ORM\Column(length: 10, options: ['default' => 'in_stock'])]
    public string $status = 'in_stock';

    /** Client destinataire et document de sortie (bon de livraison…). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ThirdParty $customer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $outDocument = null;

    #[ORM\Column]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $outAt = null;

    public function __construct()
    {
        $this->receivedAt = new \DateTimeImmutable();
    }
}
