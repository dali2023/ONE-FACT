<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Colis d'une expédition (colisage). */
#[ORM\Entity]
class ShipmentPackage
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'packages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Shipment $shipment = null;

    #[ORM\Column(length: 60)]
    public string $reference = '';

    #[ORM\Column(length: 20, options: ['default' => '0.000'])]
    public string $weightKg = '0.000';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $dimensions = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $content = null;
}
