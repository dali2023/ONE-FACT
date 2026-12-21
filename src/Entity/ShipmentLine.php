<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ShipmentLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Shipment $shipment = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?DocumentLine $orderLine = null;

    #[ORM\Column(length: 255)]
    public string $designation = '';

    #[ORM\Column(length: 20, options: ['default' => 'u'])]
    public string $unit = 'u';

    /** Quantité à préparer. */
    #[ORM\Column(length: 20, options: ['default' => '0.000'])]
    public string $quantity = '0.000';

    /** Quantité effectivement prélevée (picking). */
    #[ORM\Column(length: 20, options: ['default' => '0.000'])]
    public string $pickedQuantity = '0.000';
}
