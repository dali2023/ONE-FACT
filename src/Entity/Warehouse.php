<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Warehouse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $code = '';

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $city = null;

    /** depot | magasin */
    #[ORM\Column(length: 20)]
    public string $type = 'depot';

    #[ORM\Column]
    public bool $active = true;

    public function getTypeLabel(): string
    {
        return $this->type === 'magasin' ? 'Magasin' : 'Dépôt';
    }
}
