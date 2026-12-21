<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class EmailLog
{
    public const STATUS_LABELS = [
        'sent' => 'Envoyé',
        'logged' => 'Journalisé (SMTP inactif)',
        'failed' => 'Échec',
    ];

    public const TYPE_LABELS = [
        'reminder' => 'Relance',
        'invoice' => 'Envoi de facture',
        'test' => 'E-mail de test',
        'manual' => 'E-mail manuel',
    ];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ThirdParty $thirdParty = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?CommercialDocument $document = null;

    /** Destinataire utilisateur éventuel (e-mail de test, notification). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ORM\Column(length: 30)]
    public string $type = 'manual';

    /** email | whatsapp */
    #[ORM\Column(length: 10, options: ['default' => 'email'])]
    public string $channel = 'email';

    #[ORM\Column(length: 180)]
    public string $toEmail = '';

    #[ORM\Column(length: 255)]
    public string $subject = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $body = null;

    #[ORM\Column(length: 20)]
    public string $status = 'logged';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    /** @var list<array{name: string, mime: string, size: int}>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $attachments = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getTypeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }
}
