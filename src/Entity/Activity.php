<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Activity
{
    public const TYPES = [
        'call' => ['label' => 'Appel', 'icon' => 'phone'],
        'meeting' => ['label' => 'Rendez-vous', 'icon' => 'users'],
        'email' => ['label' => 'E-mail', 'icon' => 'mail'],
        'task' => ['label' => 'Tâche', 'icon' => 'check-square'],
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 20)]
    public string $type = 'task';

    #[ORM\Column(length: 200)]
    public string $subject = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $notes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $dueAt = null;

    #[ORM\Column]
    public bool $done = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Opportunity $opportunity = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $completedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type]['label'] ?? $this->type;
    }

    public function getTypeIcon(): string
    {
        return self::TYPES[$this->type]['icon'] ?? 'circle';
    }

    public function isOverdue(): bool
    {
        return !$this->done && $this->dueAt !== null && $this->dueAt < new \DateTimeImmutable();
    }
}
