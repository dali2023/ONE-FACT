<?php

namespace App\Service;

use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLocation;
use App\Entity\StockLocationQty;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/** Rangement par emplacement : mise en stock, transfert entre emplacements, décrément automatique à la sortie. */
class LocationService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<StockLocationQty> */
    private function rows(Product $product, ?ProductVariant $variant, Warehouse $warehouse): array
    {
        $qb = $this->em->createQueryBuilder()->select('q', 'l')->from(StockLocationQty::class, 'q')->join('q.location', 'l')
            ->andWhere('q.product = :p')->andWhere('l.warehouse = :w')->andWhere('q.quantity > 0')
            ->setParameter('p', $product)->setParameter('w', $warehouse)->orderBy('q.id', 'ASC');
        $variant ? $qb->andWhere('q.variant = :v')->setParameter('v', $variant) : $qb->andWhere('q.variant IS NULL');

        return $qb->getQuery()->getResult();
    }

    /** Quantité rangée en emplacements, par code. @return array<string, float> */
    public function locationsFor(Product $product, ?ProductVariant $variant, Warehouse $warehouse): array
    {
        $out = [];
        foreach ($this->rows($product, $variant, $warehouse) as $r) {
            $out[$r->location->code] = ($out[$r->location->code] ?? 0) + (float) $r->quantity;
        }

        return $out;
    }

    public function unallocated(Product $product, ?ProductVariant $variant, Warehouse $warehouse): float
    {
        $level = $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $product, 'warehouse' => $warehouse, 'variant' => $variant]);
        $sum = array_sum($this->locationsFor($product, $variant, $warehouse));

        return round(($level ? (float) $level->quantity : 0.0) - $sum, 3);
    }

    private function cell(StockLocation $loc, Product $product, ?ProductVariant $variant): StockLocationQty
    {
        $c = $this->em->getRepository(StockLocationQty::class)->findOneBy(['location' => $loc, 'product' => $product, 'variant' => $variant]);
        if (!$c) {
            $c = new StockLocationQty();
            $c->location = $loc;
            $c->product = $product;
            $c->variant = $variant;
            $this->em->persist($c);
        }

        return $c;
    }

    /** Range une quantité non rangée dans un emplacement. */
    public function putAway(StockLocation $loc, Product $product, ?ProductVariant $variant, float $qty): void
    {
        if ($qty <= 0) {
            throw new \DomainException('Quantité invalide.');
        }
        if (!$loc->active) {
            throw new \DomainException('Emplacement inactif.');
        }
        if ($qty > $this->unallocated($product, $variant, $loc->warehouse) + 0.0005) {
            throw new \DomainException(sprintf('Quantité supérieure au stock non rangé (%.2f).', max(0, $this->unallocated($product, $variant, $loc->warehouse))));
        }
        $c = $this->cell($loc, $product, $variant);
        $c->quantity = number_format((float) $c->quantity + $qty, 3, '.', '');
        $this->em->flush();
    }

    public function transfer(StockLocation $from, StockLocation $to, Product $product, ?ProductVariant $variant, float $qty): void
    {
        if ($qty <= 0 || $from->id === $to->id || $from->warehouse->id !== $to->warehouse->id || !$to->active) {
            throw new \DomainException('Transfert d’emplacement invalide (même dépôt, emplacements distincts, quantité positive).');
        }
        $src = $this->cell($from, $product, $variant);
        if ((float) $src->quantity + 0.0005 < $qty) {
            throw new \DomainException(sprintf('Quantité insuffisante dans %s (%.2f).', $from->code, (float) $src->quantity));
        }
        $dst = $this->cell($to, $product, $variant);
        $src->quantity = number_format((float) $src->quantity - $qty, 3, '.', '');
        $dst->quantity = number_format((float) $dst->quantity + $qty, 3, '.', '');
        $this->em->flush();
    }

    /** Appelé à chaque sortie de stock : décrémente d'abord le stock non rangé, puis les emplacements (ordre de rangement). */
    public function consume(Product $product, ?ProductVariant $variant, Warehouse $warehouse, float $qty, float $levelQuantityBefore): void
    {
        $rows = $this->rows($product, $variant, $warehouse);
        if (!$rows) {
            return;
        }
        $allocated = array_sum(array_map(static fn (StockLocationQty $r) => (float) $r->quantity, $rows));
        $unallocated = max(0.0, $levelQuantityBefore - $allocated);
        $remaining = max(0.0, $qty - $unallocated);
        foreach ($rows as $r) {
            if ($remaining <= 0.0005) {
                break;
            }
            $take = min((float) $r->quantity, $remaining);
            $r->quantity = number_format((float) $r->quantity - $take, 3, '.', '');
            $remaining -= $take;
        }
    }
}
