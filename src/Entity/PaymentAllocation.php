<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class PaymentAllocation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'allocations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Payment $payment = null;

    /**
     * Document commercial crédité par cette affectation : facture ou bon de livraison validé.
     * La colonne SQL historique reste « invoice_id » pour assurer la compatibilité des bases existantes.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'invoice_id', nullable: false, onDelete: 'RESTRICT')]
    public ?CommercialDocument $document = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $amount = '0.000';
}
