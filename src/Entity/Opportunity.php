<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Opportunity
{
    public const STAGES = [
        'new' => ['label' => 'Nouveau', 'probability' => 10, 'color' => '#64748b'],
        'qualified' => ['label' => 'Qualifié', 'probability' => 25, 'color' => '#0ea5e9'],
        'needs_analysis' => ['label' => 'Analyse du besoin', 'probability' => 40, 'color' => '#6366f1'],
        'proposal_preparing' => ['label' => 'Offre en préparation', 'probability' => 55, 'color' => '#8b5cf6'],
        'proposal_sent' => ['label' => 'Offre transmise', 'probability' => 70, 'color' => '#d946ef'],
        'negotiation' => ['label' => 'Négociation', 'probability' => 85, 'color' => '#f59e0b'],
        'won' => ['label' => 'Gagné', 'probability' => 100, 'color' => '#10b981'],
        'lost' => ['label' => 'Perdu', 'probability' => 0, 'color' => '#ef4444'],
    ];

    public const SOURCES = [
        'prospection' => 'Prospection directe',
        'site_web' => 'Site web',
        'recommandation' => 'Recommandation',
        'salon' => 'Salon / événement',
        'appel_entrant' => 'Appel entrant',
        'reseau' => 'Réseau social',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 180)]
    public string $title = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';

    #[ORM\Column]
    public int $probability = 10;

    #[ORM\Column(length: 30)]
    public string $stage = 'new';

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $source = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $expectedCloseDate = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $nextAction = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $nextActionDate = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Campaign $campaign = null;

    /** @var \Doctrine\Common\Collections\Collection<int, OpportunityCompetitor> */
    #[ORM\OneToMany(targetEntity: OpportunityCompetitor::class, mappedBy: 'opportunity', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public \Doctrine\Common\Collections\Collection $competitors;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $lostReason = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->competitors = new \Doctrine\Common\Collections\ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getStageLabel(): string
    {
        return self::STAGES[$this->stage]['label'] ?? $this->stage;
    }

    public function isClosed(): bool
    {
        return in_array($this->stage, ['won', 'lost'], true);
    }

    public function getWeightedAmount(): float
    {
        return round((float) $this->amount * $this->probability / 100, 2);
    }
}
