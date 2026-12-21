<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_audit_created', columns: ['created_at'])]
class AuditLog
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ORM\Column(length: 60)]
    public string $action = '';

    #[ORM\Column(length: 60)]
    public string $entityType = '';

    #[ORM\Column(nullable: true)]
    public ?int $entityId = null;

    #[ORM\Column(length: 255)]
    public string $summary = '';

    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $details = null;

    #[ORM\Column(length: 45, nullable: true)]
    public ?string $ip = null;

    /** Empreinte chaînée (SHA-256) : garantit l'inviolabilité du journal (voir AuditService::verify). */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $hash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getActionLabel(): string
    {
        return match ($this->action) {
            'create' => 'Création',
            'update' => 'Modification',
            'delete' => 'Suppression',
            'validate' => 'Validation',
            'cancel' => 'Annulation',
            'convert' => 'Transformation',
            'payment' => 'Règlement',
            'stock' => 'Mouvement de stock',
            'login' => 'Connexion',
            'login_failed' => 'Échec de connexion',
            'export' => 'Export',
            'reminder' => 'Relance',
            'api' => 'API',
            default => ucfirst($this->action),
        };
    }
}
