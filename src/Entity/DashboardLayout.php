<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Personnalisation du tableau de bord avancé : widgets masqués et filtres par défaut d'un utilisateur. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_dashboard_layout_user', columns: ['user_id', 'company_id'])]
class DashboardLayout
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public array $hidden = [];

    #[ORM\Column(length: 12, options: ['default' => '30d'])]
    public string $defaultPeriod = '30d';

    #[ORM\Column(length: 12, options: ['default' => 'previous'])]
    public string $defaultCompare = 'previous';
}
