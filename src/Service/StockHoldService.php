<?php

namespace App\Service;

use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockHold;
use App\Entity\StockLot;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/** Stock bloqué / quarantaine : retire une quantité de la vente, puis libération ou mise au rebut. */
class StockHoldService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly AuditService $audit,
    ) {
    }

    public function place(Product $product, ?ProductVariant $variant, Warehouse $warehouse, ?StockLot $lot, float $qty, string $kind, string $reason, User $user): StockHold
    {
        if (!$product->isStockable()) {
            throw new \DomainException('Seul un article stockable peut être bloqué.');
        }
        if (!isset(StockHold::KINDS[$kind]) || trim($reason) === '') {
            throw new \DomainException('Type et motif obligatoires.');
        }
        if ($qty <= 0) {
            throw new \DomainException('Quantité invalide.');
        }
        if ($product->usesLots() && !$lot) {
            throw new \DomainException('Choisissez le lot à bloquer.');
        }
        if ($lot && ($lot->product?->id !== $product->id || $lot->warehouse?->id !== $warehouse->id)) {
            throw new \DomainException('Lot incompatible avec l’article ou le dépôt.');
        }
        $level = $this->stock->getLevel($product, $warehouse, true, $variant);
        if ($qty > $level->getAvailable() + 0.0005) {
            throw new \DomainException(sprintf('Quantité disponible insuffisante (%.2f).', $level->getAvailable()));
        }
        if ($lot && $qty > $lot->getFreeQuantity() + 0.0005) {
            throw new \DomainException(sprintf('Quantité libre du lot insuffisante (%.2f).', $lot->getFreeQuantity()));
        }
        $h = new StockHold();
        $h->company = $product->company;
        $h->product = $product;
        $h->variant = $variant;
        $h->warehouse = $warehouse;
        $h->lot = $lot;
        $h->quantity = number_format($qty, 3, '.', '');
        $h->kind = $kind;
        $h->reason = mb_substr(trim($reason), 0, 255);
        $h->createdBy = $user;
        $level->blocked = number_format((float) $level->blocked + $qty, 3, '.', '');
        if ($lot) {
            $lot->blocked = number_format((float) $lot->blocked + $qty, 3, '.', '');
        }
        $this->em->persist($h);
        $this->em->flush();
        $this->audit->log('create', 'stock_hold', $h->id, sprintf('%s de %.2f × %s : %s', StockHold::KINDS[$kind], $qty, $product->name, $h->reason));

        return $h;
    }

    private function unblock(StockHold $h): void
    {
        $level = $this->stock->getLevel($h->product, $h->warehouse, true, $h->variant);
        $q = (float) $h->quantity;
        $level->blocked = number_format(max(0, (float) $level->blocked - $q), 3, '.', '');
        if ($h->lot) {
            $h->lot->blocked = number_format(max(0, (float) $h->lot->blocked - $q), 3, '.', '');
        }
    }

    public function release(StockHold $h, User $user, ?string $note): void
    {
        $this->assertActive($h);
        $this->unblock($h);
        $h->state = 'released';
        $h->resolvedAt = new \DateTimeImmutable();
        $h->resolutionNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $this->em->flush();
        $this->audit->log('update', 'stock_hold', $h->id, sprintf('Libération de %.2f × %s', (float) $h->quantity, $h->product->name));
    }

    public function scrap(StockHold $h, User $user, ?string $note): void
    {
        $this->assertActive($h);
        $this->unblock($h);
        $this->stock->move($h->product, $h->warehouse, -(float) $h->quantity, 'adjustment', 'REBUT-'.$h->id, 'Mise au rebut : '.$h->reason, $user, $h->company, null, 'stock_hold', $h->id, 0.0, $h->variant, null, null, $h->lot);
        $h->state = 'scrapped';
        $h->resolvedAt = new \DateTimeImmutable();
        $h->resolutionNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $this->em->flush();
        $this->audit->log('update', 'stock_hold', $h->id, sprintf('Rebut de %.2f × %s', (float) $h->quantity, $h->product->name));
    }

    private function assertActive(StockHold $h): void
    {
        if ($h->state !== 'active') {
            throw new \DomainException('Ce blocage est déjà clôturé.');
        }
    }
}
