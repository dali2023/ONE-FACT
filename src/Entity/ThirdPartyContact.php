<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Contact supplémentaire d'un tiers (en plus du contact principal de la fiche). */
#[ORM\Entity]
class ThirdPartyContact
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'contacts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column(length: 160)]
    public string $name = '';

    /** Fonction / rôle (achats, comptabilité, direction…). */
    #[ORM\Column(length: 80, nullable: true)]
    public ?string $role = null;

    #[ORM\Column(length: 180, nullable: true)]
    public ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $phone = null;
}
