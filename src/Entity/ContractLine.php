<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ContractLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Contract $contract = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Product $product = null;

    #[ORM\Column(length: 255)]
    public string $designation = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '1.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $unitPrice = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $discountPercent = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    public string $taxRate = '20.00';
}
