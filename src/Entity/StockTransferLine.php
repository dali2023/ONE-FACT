<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class StockTransferLine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?StockTransfer $transfer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public ?Product $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ProductVariant $variant = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    public string $quantity = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $quantityShipped = '0.000';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $quantityReceived = '0.000';

    /** Stock source réservé dès la validation du transfert. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $reservedQuantity = '0.000';

    /** Écart constaté à la clôture (expédié − reçu). */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, options: ['default' => '0.000'])]
    public string $quantityLost = '0.000';

    /** @var list<array{lot: string, expiry: ?string, cost: float, qty: float, received: float}>|null Lots expédiés (articles suivis par lot). */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $shippedLots = null;

    public function getInTransit(): float
    {
        return round((float) $this->quantityShipped - (float) $this->quantityReceived - (float) $this->quantityLost, 3);
    }

    public function getLabel(): string
    {
        return ($this->product?->name ?? '').($this->variant ? ' — '.$this->variant->getLabel() : '');
    }
}
