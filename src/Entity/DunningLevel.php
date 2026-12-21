<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Niveau de relance paramétrable : délai après échéance et modèle de courrier associé. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_dunning_level', columns: ['company_id', 'level'])]
class DunningLevel
{
    public const PLACEHOLDERS = ['{numero}', '{client}', '{solde}', '{devise}', '{echeance}', '{retard}', '{societe}'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column]
    public int $level = 1;

    #[ORM\Column(length: 80)]
    public string $label = '';

    /** Jours de retard à partir desquels ce niveau s'applique. */
    #[ORM\Column]
    public int $daysAfterDue = 7;

    #[ORM\Column(length: 200)]
    public string $subject = 'Relance facture {numero}';

    #[ORM\Column(type: 'text')]
    public string $body = '';

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;
}
