<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Mouvement du compte de points de fidélité d'un client. */
#[ORM\Entity]
class LoyaltyEntry
{
    public const KINDS = ['earn' => 'Gain', 'redeem' => 'Utilisation', 'adjust' => 'Ajustement'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column]
    public int $points = 0;

    #[ORM\Column(length: 10)]
    public string $kind = 'earn';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $reference = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
