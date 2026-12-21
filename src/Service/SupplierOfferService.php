<?php

namespace App\Service;

use App\Entity\Product;
use App\Entity\PurchaseRequest;
use App\Entity\SupplierOffer;
use Doctrine\ORM\EntityManagerInterface;

/** Comparaison des offres fournisseurs et application de la meilleure offre aux demandes d'achat. */
class SupplierOfferService
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly AuditService $audit)
    {
    }

    /** Offres valides applicables à une quantité, classées par prix puis délai. @return list<SupplierOffer> */
    public function ranked(Product $product, float $qty): array
    {
        $offers = array_filter(
            $this->em->getRepository(SupplierOffer::class)->findBy(['product' => $product]),
            static fn (SupplierOffer $o) => $o->isValid() && (float) $o->minQuantity <= $qty + 0.0005,
        );
        usort($offers, static fn (SupplierOffer $a, SupplierOffer $b) => [(float) $a->unitPrice, $a->leadTimeDays] <=> [(float) $b->unitPrice, $b->leadTimeDays]);

        return array_values($offers);
    }

    /** Applique à chaque ligne libre la meilleure offre (fournisseur + coût estimé). @return int lignes mises à jour */
    public function applyBest(PurchaseRequest $req): int
    {
        if (!in_array($req->status, ['draft', 'submitted', 'approved'], true)) {
            throw new \DomainException('Cette demande n’est plus modifiable.');
        }
        $n = 0;
        foreach ($req->lines as $l) {
            if ($l->purchaseOrder) {
                continue;
            }
            $best = $this->ranked($l->product, (float) $l->quantity)[0] ?? null;
            if ($best) {
                $l->supplier = $best->supplier;
                $l->estimatedCost = $best->unitPrice;
                ++$n;
            }
        }
        $this->em->flush();
        $this->audit->log('update', 'purchase_request', $req->id, sprintf('Meilleures offres appliquées sur %s (%d ligne(s))', $req->reference, $n));

        return $n;
    }
}
