<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ReturnNoteLine
{
    public const REASONS = [
        'defective' => 'Produit défectueux',
        'wrong_item' => 'Erreur de référence',
        'damaged_transport' => 'Endommagé au transport',
        'not_ordered' => 'Non commandé / excédent',
        'expired' => 'Périmé / date courte',
        'customer_choice' => 'Rétractation / choix du client',
        'other' => 'Autre',
    ];

    public const CONDITIONS = [
        'good' => 'Bon état (revendable)',
        'opened' => 'Ouvert / emballage abîmé',
        'damaged' => 'Endommagé',
        'defective' => 'Défectueux',
        'expired' => 'Périmé',
    ];

    /** Destination d'un retour client. */
    public const DESTINATIONS = [
        'restock' => 'Remise en stock',
        'quarantine' => 'Quarantaine (contrôle)',
        'scrap' => 'Rebut / destruction',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ReturnNote $returnNote = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    /** Ligne du document d'origine (pour plafonner les quantités retournables). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?DocumentLine $sourceLine = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $unitPrice = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $taxRate = '0.00';

    #[ORM\Column(length: 20)]
    public string $reason = 'other';

    #[ORM\Column(name: 'item_condition', length: 20)]
    public string $condition = 'good';

    #[ORM\Column(length: 20)]
    public string $destination = 'restock';

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $lotNumber = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $expiryDate = null;

    public function getLabel(): string
    {
        return ($this->product?->name ?? '').($this->variant ? ' — '.$this->variant->getLabel() : '');
    }
}
