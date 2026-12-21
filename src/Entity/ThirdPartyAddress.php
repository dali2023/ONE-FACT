<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Adresse supplémentaire d'un tiers : facturation, livraison ou autre site. */
#[ORM\Entity]
class ThirdPartyAddress
{
    public const KINDS = ['billing' => 'Facturation', 'delivery' => 'Livraison', 'other' => 'Autre site'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'addresses')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column(length: 20)]
    public string $kind = 'delivery';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $label = null;

    #[ORM\Column(length: 255)]
    public string $address = '';

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 80, nullable: true)]
    public ?string $country = null;

    public function getKindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
