<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Tâche asynchrone (webhooks sortants…) traitée par `app:jobs:work`, avec reprises et délai croissant. */
#[ORM\Entity]
#[ORM\Index(name: 'idx_async_job_due', columns: ['status', 'available_at'])]
class AsyncJob
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 40)]
    public string $type = '';

    #[ORM\Column(type: Types::JSON)]
    public array $payload = [];

    /** pending | running | done | failed */
    #[ORM\Column(length: 12)]
    public string $status = 'pending';

    #[ORM\Column]
    public int $attempts = 0;

    #[ORM\Column]
    public int $maxAttempts = 5;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $availableAt;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $lastError = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $finishedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->availableAt = new \DateTimeImmutable();
    }
}
