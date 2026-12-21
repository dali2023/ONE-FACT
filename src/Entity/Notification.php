<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Notification interne (alerte, tâche, message) destinée à un utilisateur ; dédoublonnée par clé. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_notif_user_read', columns: ['recipient_id', 'read_at'])]
#[ORM\UniqueConstraint(name: 'uniq_notif_dedupe', columns: ['recipient_id', 'dedupe_key'])]
class Notification
{
    public const TYPES = [
        'alert' => 'Alerte', 'task' => 'Tâche', 'message' => 'Message', 'info' => 'Information',
    ];

    public const SEVERITIES = ['info' => 'info', 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?User $recipient = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $sender = null;

    #[ORM\Column(length: 12)]
    public string $type = 'info';

    #[ORM\Column(length: 10)]
    public string $severity = 'info';

    #[ORM\Column(length: 200)]
    public string $title = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $body = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $url = null;

    /** Clé de dédoublonnage (ex. « overdue:INV-0001 ») : une même clé ne notifie qu'une fois le destinataire. */
    #[ORM\Column(length: 120, nullable: true)]
    public ?string $dedupeKey = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $readAt = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isRead(): bool
    {
        return $this->readAt !== null;
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
