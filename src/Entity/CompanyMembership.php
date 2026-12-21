<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_membership_user_company', columns: ['user_id', 'company_id'])]
class CompanyMembership
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    /** Rôle effectif de l'utilisateur dans cette société (clé de User::ROLE_CHOICES). */
    #[ORM\Column(length: 30)]
    public string $role = 'commercial';

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getRoleLabel(): string
    {
        return User::ROLE_CHOICES[$this->role]['label'] ?? ucfirst($this->role);
    }
}
