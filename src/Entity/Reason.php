<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Motif paramétrable (ajustement de stock, retour, annulation, blocage, avoir…). */
#[ORM\Entity]
#[ORM\Index(name: 'idx_reason_type', columns: ['company_id', 'type', 'active'])]
class Reason
{
    public const TYPES = ['adjustment' => 'Ajustement / inventaire', 'return' => 'Retour', 'cancellation' => 'Annulation', 'hold' => 'Blocage / quarantaine', 'credit_note' => 'Avoir', 'discount' => 'Remise exceptionnelle'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 20)]
    public string $type = 'adjustment';

    #[ORM\Column(length: 160)]
    public string $label = '';

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;
}
