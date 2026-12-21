<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Vue d'état sauvegardée : jeu de données, colonnes, filtres, regroupement et tri. */
#[ORM\Entity]
class ReportDefinition
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $owner = null;

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 30)]
    public string $dataset = 'documents';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    public array $columns = [];

    /** @var list<array{field: string, op: string, value: string}> */
    #[ORM\Column(type: Types::JSON)]
    public array $filters = [];

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $groupBy = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $sortBy = null;

    #[ORM\Column(length: 4, options: ['default' => 'asc'])]
    public string $sortDir = 'asc';

    /** Visible de tous les utilisateurs de la société. */
    #[ORM\Column(options: ['default' => false])]
    public bool $shared = false;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    /** @return array{dataset: string, columns: list<string>, filters: list<array{field: string, op: string, value: string}>, groupBy: ?string, sortBy: ?string, sortDir: string} */
    public function toSpec(): array
    {
        return ['dataset' => $this->dataset, 'columns' => $this->columns, 'filters' => $this->filters, 'groupBy' => $this->groupBy, 'sortBy' => $this->sortBy, 'sortDir' => $this->sortDir];
    }
}
