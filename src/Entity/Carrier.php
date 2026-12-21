<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Transporteur ; le modèle d'URL de suivi contient le jeton {tracking}. */
#[ORM\Entity]
class Carrier
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 120)]
    public string $name = '';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $trackingUrl = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    public function trackingLink(?string $tracking): ?string
    {
        if (!$this->trackingUrl || !$tracking) {
            return null;
        }
        $url = str_replace('{tracking}', rawurlencode($tracking), $this->trackingUrl);

        return preg_match('#^https?://#i', $url) ? $url : null;
    }
}
