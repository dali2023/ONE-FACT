<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class WebhookDelivery
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?WebhookEndpoint $endpoint = null;

    #[ORM\Column(length: 80)]
    public string $event = '';

    #[ORM\Column(type: Types::JSON)]
    public array $payload = [];

    #[ORM\Column(length: 20)]
    public string $status = 'pending';

    #[ORM\Column(nullable: true)]
    public ?int $responseCode = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $responseBody = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $error = null;

    #[ORM\Column(options: ['default' => 1])]
    public int $attempts = 1;

    #[ORM\Column(nullable: true)]
    public ?int $durationMs = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
