<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Concurrent en lice sur une opportunité. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_opp_competitor', columns: ['opportunity_id', 'competitor_id'])]
class OpportunityCompetitor
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'competitors')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Opportunity $opportunity = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Competitor $competitor = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2, nullable: true)]
    public ?string $price = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $note = null;
}
