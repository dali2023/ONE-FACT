<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'uniq_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const ROLE_CHOICES = [
        'admin' => ['label' => 'Administrateur', 'role' => 'ROLE_ADMIN', 'description' => 'Accès complet, paramétrage, utilisateurs et audit.'],
        'direction' => ['label' => 'Direction', 'role' => 'ROLE_DIRECTION', 'description' => 'Vision consolidée, validation et pilotage.'],
        'commercial' => ['label' => 'Commercial', 'role' => 'ROLE_COMMERCIAL', 'description' => 'Portefeuille personnel : prospects, devis, commandes.'],
        'achat' => ['label' => 'Achats', 'role' => 'ROLE_ACHAT', 'description' => 'Fournisseurs, commandes et réceptions.'],
        'stock' => ['label' => 'Stock & logistique', 'role' => 'ROLE_STOCK', 'description' => 'Stocks, mouvements, transferts et inventaires.'],
        'facturier' => ['label' => 'Facturation & finance', 'role' => 'ROLE_FACTURIER', 'description' => 'Factures, avoirs, règlements et recouvrement.'],
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    public string $email = '';

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 255)]
    public string $password = '';

    #[ORM\Column(length: 30)]
    public string $role = 'commercial';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public array $roles = [];

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column]
    public bool $active = true;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    public ?string $apiToken = null;

    #[ORM\Column(length: 7)]
    public string $color = '#3b5bfd';

    /** Langue préférée de l'utilisateur : fr, en, ar (null = langue de la société). */
    #[ORM\Column(length: 5, nullable: true)]
    public ?string $locale = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $lastLoginAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function setRole(string $role): self
    {
        if (!isset(self::ROLE_CHOICES[$role])) {
            $role = 'commercial';
        }
        $this->role = $role;
        $this->roles = [self::ROLE_CHOICES[$role]['role']];

        return $this;
    }

    public function getRoleLabel(): string
    {
        return self::ROLE_CHOICES[$this->role]['label'] ?? ucfirst($this->role);
    }

    public function getLocale(): string
    {
        return $this->locale ?: 'fr';
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';
        if ($this->role === 'admin' && !in_array('ROLE_ADMIN', $roles, true)) {
            $roles[] = 'ROLE_ADMIN';
        }

        return array_values(array_unique($roles));
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function eraseCredentials(): void
    {
    }

    public function getInitials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials ?: 'U';
    }
}
