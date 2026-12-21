<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Désignation et description d'un article dans une langue (fr, en, ar…). */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_product_translation', columns: ['product_id', 'locale'])]
class ProductTranslation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Product $product = null;

    #[ORM\Column(length: 5)]
    public string $locale = 'en';

    #[ORM\Column(length: 255)]
    public string $name = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;
}
