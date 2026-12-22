<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Campagne de prospection : cible de tiers suivie jusqu'à la conversion en opportunité. */
#[ORM\Entity]
class Campaign
{
    public const CHANNELS = ['email' => 'E-mailing', 'phone' => 'Phoning', 'event' => 'Salon / événement', 'other' => 'Autre'];
    public const STATUSES = ['draft' => 'Brouillon', 'active' => 'En cours', 'done' => 'Terminée'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 160)]
    public string $name = '';

    #[ORM\Column(length: 20)]
    public string $channel = 'email';

    #[ORM\Column(length: 20)]
    public string $status = 'draft';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $endDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $budget = '0.000';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $objective = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    /** @var Collection<int, CampaignTarget> */
    #[ORM\OneToMany(targetEntity: CampaignTarget::class, mappedBy: 'campaign', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $targets;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->targets = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }
}
