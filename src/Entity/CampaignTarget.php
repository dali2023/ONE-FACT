<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_campaign_target', columns: ['campaign_id', 'third_party_id'])]
class CampaignTarget
{
    public const STATUSES = ['targeted' => 'Ciblé', 'contacted' => 'Contacté', 'responded' => 'A répondu', 'converted' => 'Converti', 'declined' => 'Décliné'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'targets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Campaign $campaign = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column(length: 20)]
    public string $status = 'targeted';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $contactedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;
}
