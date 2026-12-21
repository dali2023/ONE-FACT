<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Product;
use App\Entity\StockLot;
use App\Entity\StockSerial;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/** Suivi des numéros de série individuels (maintenu par StockService à chaque mouvement). */
class SerialService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<string> */
    public function parse(?string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', trim((string) $raw)) ?: [];

        return array_values(array_unique(array_filter(array_map(static fn (string $s) => mb_substr(trim($s), 0, 60), $parts), static fn (string $s) => $s !== '')));
    }

    public function markIn(Product $product, StockLot $lot, Warehouse $warehouse): void
    {
        $s = $this->em->getRepository(StockSerial::class)->findOneBy(['product' => $product, 'serialNumber' => $lot->lotNumber]);
        if (!$s) {
            $s = new StockSerial();
            $s->company = $product->company;
            $s->product = $product;
            $s->serialNumber = $lot->lotNumber;
            $this->em->persist($s);
        } elseif ($s->status === 'in_stock' && $s->lot === $lot) {
            return;
        }
        $s->variant = $lot->variant;
        $s->warehouse = $warehouse;
        $s->lot = $lot;
        $s->status = 'in_stock';
        $s->customer = null;
        $s->outDocument = null;
        $s->outAt = null;
    }

    public function markOut(Product $product, StockLot $lot, string $movementType, ?string $sourceType, ?int $sourceId): void
    {
        $s = $this->em->getRepository(StockSerial::class)->findOneBy(['product' => $product, 'serialNumber' => $lot->lotNumber]);
        if (!$s) {
            return;
        }
        $s->status = $movementType === 'delivery' ? 'sold' : 'out';
        $s->outAt = new \DateTimeImmutable();
        if ($sourceType === 'delivery' && $sourceId) {
            $doc = $this->em->getRepository(CommercialDocument::class)->find($sourceId);
            $s->outDocument = $doc;
            $s->customer = $doc?->thirdParty;
        }
    }

    /** @return list<StockSerial> */
    public function forDocument(CommercialDocument $doc): array
    {
        return $this->em->getRepository(StockSerial::class)->findBy(['outDocument' => $doc], ['id' => 'ASC']);
    }
}
