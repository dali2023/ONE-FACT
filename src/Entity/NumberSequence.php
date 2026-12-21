<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_sequence_scope', columns: ['company_id', 'doc_type', 'year'])]
class NumberSequence
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $docType = '';

    #[ORM\Column]
    public int $year = 0;

    #[ORM\Column]
    public int $lastNumber = 0;
}
