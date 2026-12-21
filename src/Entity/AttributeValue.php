<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Valeur de référentiel pour un axe de variante (Taille, Couleur, ou axe personnalisé).
 * Sert à la génération de matrice, à la normalisation des imports et à l'éviter les fautes de saisie.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_attribute_value', columns: ['company_id', 'attribute', 'value'])]
class AttributeValue
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    /** Nom de l'axe : « Taille », « Couleur », … */
    #[ORM\Column(length: 40)]
    public string $attribute = '';

    #[ORM\Column(length: 60)]
    public string $value = '';

    /** Code court utilisé dans les SKU générés (ex. « XL », « ROU »). */
    #[ORM\Column(length: 12)]
    public string $code = '';

    /** Couleur d'affichage (#RRGGBB) pour l'axe Couleur. */
    #[ORM\Column(length: 7, nullable: true)]
    public ?string $hex = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
