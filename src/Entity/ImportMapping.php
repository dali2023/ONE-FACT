<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Modèle d'import enregistré : associe des en-têtes de colonnes à des champs cibles.
 * Réutilisable pour tout fichier présentant les mêmes en-têtes.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_import_mapping_company_name', columns: ['company_id', 'entity_type', 'name'])]
class ImportMapping
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    /** Type d'objet importé (product). */
    #[ORM\Column(length: 30)]
    public string $entityType = 'product';

    #[ORM\Column(length: 120)]
    public string $name = '';

    /** @var array<string, string> en-tête normalisé => champ cible */
    #[ORM\Column(type: Types::JSON)]
    public array $mapping = [];

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $options = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
