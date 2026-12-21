<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Banque / compte bancaire de la société, rattaché aux règlements. */
#[ORM\Entity]
class BankAccount
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $bankName = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $iban = null;

    #[ORM\Column(length: 11, nullable: true)]
    public ?string $bic = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    public function getLabel(): string
    {
        return $this->name.($this->iban ? ' — '.$this->iban : '');
    }
}
