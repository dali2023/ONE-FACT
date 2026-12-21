<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class PurchaseRequestLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?PurchaseRequest $request = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    /** Fournisseur retenu pour la commande. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ThirdParty $supplier = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $estimatedCost = '0.000';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;

    /** Commande fournisseur générée pour cette ligne. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $purchaseOrder = null;

    public function getLabel(): string
    {
        return ($this->product?->name ?? '').($this->variant ? ' — '.$this->variant->getLabel() : '');
    }
}
