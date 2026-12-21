<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class WebhookEndpoint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $name = null;

    #[ORM\Column(length: 500)]
    public string $url = '';

    /** Clé secrète de signature HMAC SHA-256 (en-tête X-OneFact-Signature). */
    #[ORM\Column(length: 120, nullable: true)]
    public ?string $secret = null;

    /** @var list<string> Événements abonnés : « * », « document.* », « document.validate »… */
    #[ORM\Column(type: Types::JSON)]
    public array $events = ['*'];

    #[ORM\Column]
    public bool $active = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $lastDeliveryAt = null;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $lastStatus = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isSubscribed(string $event): bool
    {
        if (!$this->active) {
            return false;
        }
        $events = $this->events ?: ['*'];
        foreach ($events as $pattern) {
            $pattern = (string) $pattern;
            if ($pattern === '*' || $pattern === $event) {
                return true;
            }
            if (str_ends_with($pattern, '*') && str_starts_with($event, substr($pattern, 0, -1))) {
                return true;
            }
        }

        return false;
    }
}
