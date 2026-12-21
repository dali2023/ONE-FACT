<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\Shipment;
use App\Entity\ShipmentLine;
use App\Entity\ShipmentPackage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Préparation (picking), colisage, expédition (génère et valide le BL) et preuve de livraison. */
class ShipmentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly DocumentService $documents,
        private readonly AuditService $audit,
    ) {
    }

    /** Quantité restant à préparer par ligne de commande (reliquat BL − préparations en cours). @return array<int, float> */
    public function preparable(CommercialDocument $order): array
    {
        if ($order->type !== 'order' || !in_array($order->status, ['confirmed', 'partially_delivered'], true)) {
            return [];
        }
        $out = [];
        foreach ($this->documents->getRemainingLines($order, 'delivery') as $row) {
            $out[$row['line']->id] = $row['remaining'];
        }
        foreach ($this->em->getRepository(Shipment::class)->findBy(['order' => $order]) as $s) {
            if (!$s->isActive()) {
                continue;
            }
            foreach ($s->lines as $l) {
                $id = $l->orderLine->id;
                if (isset($out[$id])) {
                    $out[$id] -= (float) $l->quantity;
                }
            }
        }

        return array_filter($out, static fn (float $q) => $q > 0.0005);
    }

    /** @param array<int|string, mixed> $quantities quantités par id de ligne de commande (défaut : tout le reliquat) */
    public function create(CommercialDocument $order, User $user, array $quantities = []): Shipment
    {
        $avail = $this->preparable($order);
        if (!$avail) {
            throw new \DomainException('Rien à préparer : la commande n’est pas confirmée ou tout est déjà préparé/livré.');
        }
        $s = new Shipment();
        $s->company = $order->company;
        $s->order = $order;
        $s->createdBy = $user;
        $s->number = $this->numbers->generate($order->company, 'shipment');
        foreach ($order->lines as $line) {
            if (!isset($avail[$line->id]) || !($line->product?->isStockable() || $line->product?->isKit())) {
                continue;
            }
            $q = array_key_exists($line->id, $quantities) ? (float) str_replace(',', '.', (string) $quantities[$line->id]) : $avail[$line->id];
            if ($q <= 0.0005) {
                continue;
            }
            if ($q > $avail[$line->id] + 0.0005) {
                throw new \DomainException(sprintf('Quantité trop élevée pour « %s » (disponible à préparer : %.2f).', $line->designation, $avail[$line->id]));
            }
            $sl = new ShipmentLine();
            $sl->shipment = $s;
            $sl->orderLine = $line;
            $sl->designation = $line->designation;
            $sl->unit = $line->unit;
            $sl->quantity = number_format($q, 3, '.', '');
            $s->lines->add($sl);
        }
        if ($s->lines->isEmpty()) {
            throw new \DomainException('Aucune ligne stockable à préparer.');
        }
        $this->em->persist($s);
        $this->em->flush();
        $this->audit->log('create', 'shipment', $s->id, sprintf('Préparation %s pour %s', $s->number, $order->number));

        return $s;
    }

    /** @param array<int|string, mixed> $picked quantités prélevées par id de ligne d'expédition */
    public function pick(Shipment $s, array $picked): void
    {
        $this->assertStatus($s, ['preparing', 'packed']);
        foreach ($s->lines as $l) {
            $q = (float) str_replace(',', '.', (string) ($picked[$l->id] ?? $l->pickedQuantity));
            if ($q < 0 || $q > (float) $l->quantity + 0.0005) {
                throw new \DomainException(sprintf('Quantité prélevée invalide pour « %s ».', $l->designation));
            }
            $l->pickedQuantity = number_format($q, 3, '.', '');
        }
        $s->status = 'preparing';
        $this->em->flush();
    }

    public function addPackage(Shipment $s, string $reference, float $weight, ?string $dimensions, ?string $content): void
    {
        $this->assertStatus($s, ['preparing', 'packed']);
        $reference = trim($reference) ?: sprintf('%s-C%d', $s->number, $s->packages->count() + 1);
        if ($weight < 0) {
            throw new \DomainException('Poids invalide.');
        }
        $p = new ShipmentPackage();
        $p->shipment = $s;
        $p->reference = mb_substr($reference, 0, 60);
        $p->weightKg = number_format($weight, 3, '.', '');
        $p->dimensions = $dimensions !== null && trim($dimensions) !== '' ? mb_substr(trim($dimensions), 0, 120) : null;
        $p->content = $content !== null && trim($content) !== '' ? mb_substr(trim($content), 0, 255) : null;
        $s->packages->add($p);
        $this->em->flush();
    }

    public function removePackage(Shipment $s, int $packageId): void
    {
        $this->assertStatus($s, ['preparing', 'packed']);
        foreach ($s->packages as $p) {
            if ($p->id === $packageId) {
                $s->packages->removeElement($p);
            }
        }
        if ($s->packages->isEmpty()) {
            $s->status = 'preparing';
        }
        $this->em->flush();
    }

    /** Clôture le colisage : tout doit être prélevé et au moins un colis créé. */
    public function markPacked(Shipment $s): void
    {
        $this->assertStatus($s, ['preparing']);
        foreach ($s->lines as $l) {
            if ((float) $l->pickedQuantity + 0.0005 < (float) $l->quantity) {
                throw new \DomainException(sprintf('« %s » n’est pas entièrement prélevé.', $l->designation));
            }
        }
        if ($s->packages->isEmpty()) {
            throw new \DomainException('Ajoutez au moins un colis.');
        }
        $s->status = 'packed';
        $this->em->flush();
    }

    /** Expédie : génère le BL des quantités prélevées et le valide (sortie de stock). */
    public function ship(Shipment $s, User $user, ?int $carrierId, ?string $tracking): void
    {
        $this->assertStatus($s, ['packed']);
        $quantities = [];
        foreach ($s->lines as $l) {
            $quantities[$l->orderLine->id] = (float) $l->pickedQuantity;
        }
        // Les lignes stockables non concernées par cette expédition ne doivent pas être livrées (services : livrés avec le BL).
        foreach ($s->order->lines as $ol) {
            if ($ol->product?->isStockable() || $ol->product?->isKit()) {
                $quantities[$ol->id] ??= 0.0;
            }
        }
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $bl = $this->documents->createFromSource($s->order, $user, $quantities);
            $this->documents->validateDelivery($bl, $user);
            $s->deliveryNote = $bl;
            $s->carrier = $carrierId ? $this->em->getRepository(\App\Entity\Carrier::class)->findOneBy(['id' => $carrierId, 'company' => $s->company]) : null;
            $s->trackingNumber = $tracking !== null && trim($tracking) !== '' ? mb_substr(trim($tracking), 0, 120) : null;
            $s->status = 'shipped';
            $s->shippedAt = new \DateTimeImmutable();
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            if ($this->em->isOpen()) {
                $this->em->clear();
            }
            throw $e instanceof \DomainException ? $e : new \DomainException('Expédition impossible : '.$e->getMessage());
        }
        $this->audit->log('update', 'shipment', $s->id, sprintf('Expédition %s expédiée (BL %s)', $s->number, $s->deliveryNote->number));
    }

    public function deliver(Shipment $s, ?string $signedBy, ?string $note, ?string $storedFile): void
    {
        $this->assertStatus($s, ['shipped']);
        if (trim((string) $signedBy) === '' && !$storedFile) {
            throw new \DomainException('Indiquez le signataire ou joignez une preuve de livraison.');
        }
        $s->signedBy = $signedBy !== null && trim($signedBy) !== '' ? mb_substr(trim($signedBy), 0, 120) : null;
        $s->proofNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $s->proofFile = $storedFile;
        $s->status = 'delivered';
        $s->deliveredAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->log('update', 'shipment', $s->id, sprintf('Livraison confirmée %s', $s->number));
    }

    public function cancel(Shipment $s): void
    {
        $this->assertStatus($s, ['preparing', 'packed']);
        $s->status = 'cancelled';
        $this->em->flush();
        $this->audit->log('update', 'shipment', $s->id, sprintf('Préparation %s annulée', $s->number));
    }

    /** @param list<string> $allowed */
    private function assertStatus(Shipment $s, array $allowed): void
    {
        if (!in_array($s->status, $allowed, true)) {
            throw new \DomainException(sprintf('Action impossible : expédition « %s ».', $s->getStatusLabel()));
        }
    }
}
