<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockTransfer;
use App\Entity\StockTransferLine;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Transferts inter-dépôts à statuts : brouillon → demandé → validé → préparé → expédié
 * → reçu (partiellement) → clôturé, avec stock en transit et écarts de réception.
 *
 * Effets stock : sortie du dépôt source à l'expédition, entrée au dépôt cible à chaque réception.
 * Le stock « en transit » = expédié − reçu − écart clôturé.
 */
class StockTransferService
{
    private const TRANSITIONS = [
        'draft' => ['requested', 'cancelled'],
        'requested' => ['validated', 'draft', 'cancelled'],
        'validated' => ['prepared', 'cancelled'],
        'prepared' => ['shipped', 'cancelled'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * @param list<array{product: Product, variant: ?ProductVariant, quantity: float}> $lines
     */
    public function create(Company $company, User $user, Warehouse $from, Warehouse $to, array $lines, ?string $reason): StockTransfer
    {
        if ($from->id === $to->id) {
            throw new \DomainException('Le dépôt de destination doit être différent du dépôt source.');
        }
        if (!$lines) {
            throw new \DomainException('Ajoutez au moins une ligne au transfert.');
        }
        $transfer = new StockTransfer();
        $transfer->company = $company;
        $transfer->reference = $this->numbers->generate($company, 'stock_transfer');
        $transfer->fromWarehouse = $from;
        $transfer->toWarehouse = $to;
        $transfer->reason = $reason ?: null;
        $transfer->createdBy = $user;
        $seen = [];
        foreach ($lines as $row) {
            $key = $row['product']->id.'-'.($row['variant']?->id ?? 0);
            if (isset($seen[$key])) {
                throw new \DomainException(sprintf('L’article « %s » apparaît plusieurs fois.', $row['product']->name));
            }
            $seen[$key] = true;
            if ($row['quantity'] <= 0) {
                throw new \DomainException('Chaque quantité doit être supérieure à zéro.');
            }
            $line = new StockTransferLine();
            $line->transfer = $transfer;
            $line->product = $row['product'];
            $line->variant = $row['variant'];
            $line->quantity = number_format($row['quantity'], 3, '.', '');
            $transfer->lines->add($line);
        }
        $this->em->persist($transfer);
        $this->em->flush();
        $this->audit->log('create', 'stock_transfer', $transfer->id, sprintf('Transfert %s créé (%s → %s, %d ligne(s))', $transfer->reference, $from->name, $to->name, count($lines)));

        return $transfer;
    }

    /** Étapes sans effet sur le stock : demander, valider, préparer, annuler, repasser en brouillon. */
    public function transition(StockTransfer $transfer, string $to, User $user): void
    {
        if (!in_array($to, self::TRANSITIONS[$transfer->status] ?? [], true)) {
            throw new \DomainException(sprintf('Transition impossible : « %s » → « %s ».', $transfer->getStatusLabel(), StockTransfer::STATUS_LABELS[$to] ?? $to));
        }
        // Séparation des tâches : le validateur doit être différent du demandeur, sauf direction/administrateur.
        if ($to === 'validated') {
            if ($transfer->createdBy?->id === $user->id && !$this->permissions->canOverrideControls($user)) {
                throw new \DomainException('Séparation des tâches : un autre utilisateur doit valider ce transfert (ou la direction).');
            }
            $transfer->validatedBy = $user;
        }
        $from = $transfer->status;
        if ($to === 'validated') {
            $this->reserveSource($transfer);
        } elseif ($to === 'cancelled' || $to === 'draft') {
            $this->releaseSource($transfer);
        }
        $transfer->status = $to;
        $this->em->flush();
        $this->audit->log('update', 'stock_transfer', $transfer->id, sprintf('Transfert %s : %s → %s', $transfer->reference, StockTransfer::STATUS_LABELS[$from], $transfer->getStatusLabel()));
    }

    /** Réserve le stock du dépôt source à la validation : tout ou rien. */
    private function reserveSource(StockTransfer $transfer): void
    {
        $done = [];
        foreach ($transfer->lines as $line) {
            if (!$line->product->isStockable()) {
                continue;
            }
            $q = (float) $line->quantity;
            $got = $this->stock->reserve($line->product, $transfer->fromWarehouse, $q, $line->variant);
            if ($got > 0.0005) {
                $line->reservedQuantity = number_format($got, 3, '.', '');
                $done[] = $line;
            }
            if ($got + 0.0005 < $q) {
                foreach ($done as $l) {
                    $this->stock->releaseReservation($l->product, $transfer->fromWarehouse, (float) $l->reservedQuantity, $l->variant);
                    $l->reservedQuantity = '0.000';
                }
                throw new \DomainException(sprintf('Stock source insuffisant pour « %s » : %.2f réservable(s), %.2f demandé(s).', $line->getLabel(), $got, $q));
            }
        }
    }

    private function releaseSource(StockTransfer $transfer): void
    {
        foreach ($transfer->lines as $line) {
            if ((float) $line->reservedQuantity > 0.0005) {
                $this->stock->releaseReservation($line->product, $transfer->fromWarehouse, (float) $line->reservedQuantity, $line->variant);
                $line->reservedQuantity = '0.000';
            }
        }
    }

    /**
     * Expédition : sortie du dépôt source. $shipped = [lineId => quantité] (défaut : quantité demandée).
     *
     * @param array<int, float> $shipped
     */
    public function ship(StockTransfer $transfer, User $user, array $shipped = []): void
    {
        if ($transfer->status !== 'prepared') {
            throw new \DomainException('Seul un transfert préparé peut être expédié.');
        }
        // Contrôles avant toute écriture : une exception levée dans la transaction fermerait l'EntityManager.
        $total = 0.0;
        foreach ($transfer->lines as $line) {
            $qty = round((float) ($shipped[$line->id] ?? $line->quantity), 3);
            if ($qty < 0 || $qty > (float) $line->quantity + 0.0005) {
                throw new \DomainException(sprintf('Quantité expédiée invalide pour « %s » (maximum %s).', $line->getLabel(), $line->quantity));
            }
            $total += $qty;
        }
        if ($total <= 0.0005) {
            throw new \DomainException('Aucune quantité à expédier.');
        }
        $this->em->wrapInTransaction(function () use ($transfer, $user, $shipped): void {
            $total = 0.0;
            foreach ($transfer->lines as $line) {
                $qty = round((float) ($shipped[$line->id] ?? $line->quantity), 3);
                if ($qty < 0 || $qty > (float) $line->quantity + 0.0005) {
                    throw new \DomainException(sprintf('Quantité expédiée invalide pour « %s » (maximum %s).', $line->getLabel(), $line->quantity));
                }
                if ($qty <= 0.0005) {
                    if ((float) $line->reservedQuantity > 0.0005) {
                        $this->stock->releaseReservation($line->product, $transfer->fromWarehouse, (float) $line->reservedQuantity, $line->variant);
                        $line->reservedQuantity = '0.000';
                    }
                    continue;
                }
                $product = $line->product;
                $lots = null;
                if ($product->usesLots()) {
                    $lots = [];
                    $remaining = $qty;
                    foreach ($this->stock->findLotsForConsumption($product, $line->variant, $transfer->fromWarehouse) as $lot) {
                        if ($remaining <= 0.0005) {
                            break;
                        }
                        $take = min($lot->getFreeQuantity(), $remaining);
                        if ($take > 0.0005) {
                            $lots[] = ['lot' => $lot->lotNumber, 'expiry' => $lot->expiryDate?->format('Y-m-d'), 'cost' => (float) $lot->unitCost, 'qty' => round($take, 3), 'received' => 0.0];
                            $remaining = round($remaining - $take, 3);
                        }
                    }
                    if ($remaining > 0.0005) {
                        throw new \DomainException(sprintf('Lots insuffisants pour expédier « %s ».', $line->getLabel()));
                    }
                }
                $this->stock->move($product, $transfer->fromWarehouse, -$qty, 'transfer_out', $transfer->reference, 'Expédition vers '.$transfer->toWarehouse->name, $user, $transfer->company, $product->getValuationCost(), 'stock_transfer', $transfer->id, (float) $line->reservedQuantity, $line->variant);
                $line->reservedQuantity = '0.000';
                $line->quantityShipped = number_format($qty, 3, '.', '');
                $line->shippedLots = $lots;
                $total += $qty;
            }
            if ($total <= 0.0005) {
                throw new \DomainException('Aucune quantité à expédier.');
            }
            $transfer->status = 'shipped';
            $transfer->shippedAt = new \DateTimeImmutable();
            $this->em->flush();
        });
        $this->audit->log('update', 'stock_transfer', $transfer->id, sprintf('Transfert %s expédié (%s en transit)', $transfer->reference, $transfer->getInTransit()));
    }

    /**
     * Réception (totale ou partielle) au dépôt cible. $received = [lineId => quantité].
     *
     * @param array<int, float> $received
     */
    public function receive(StockTransfer $transfer, User $user, array $received): void
    {
        if (!in_array($transfer->status, ['shipped', 'partially_received'], true)) {
            throw new \DomainException('Ce transfert n’est pas en attente de réception.');
        }
        $anyQty = false;
        foreach ($transfer->lines as $line) {
            $qty = round((float) ($received[$line->id] ?? 0), 3);
            if ($qty <= 0.0005) {
                continue;
            }
            if ($qty > $line->getInTransit() + 0.0005) {
                throw new \DomainException(sprintf('Réception supérieure au restant en transit pour « %s » (%s).', $line->getLabel(), $line->getInTransit()));
            }
            $anyQty = true;
        }
        if (!$anyQty) {
            throw new \DomainException('Saisissez au moins une quantité reçue.');
        }
        $this->em->wrapInTransaction(function () use ($transfer, $user, $received): void {
            $any = false;
            foreach ($transfer->lines as $line) {
                $qty = round((float) ($received[$line->id] ?? 0), 3);
                if ($qty <= 0.0005) {
                    continue;
                }
                if ($qty > $line->getInTransit() + 0.0005) {
                    throw new \DomainException(sprintf('Réception supérieure au restant en transit pour « %s » (%s).', $line->getLabel(), $line->getInTransit()));
                }
                $product = $line->product;
                $reason = 'Réception depuis '.$transfer->fromWarehouse->name;
                if ($line->shippedLots) {
                    $lots = $line->shippedLots;
                    $remaining = $qty;
                    foreach ($lots as $i => $lot) {
                        $free = round($lot['qty'] - $lot['received'], 3);
                        if ($remaining <= 0.0005) {
                            break;
                        }
                        if ($free <= 0.0005) {
                            continue;
                        }
                        $take = min($free, $remaining);
                        $expiry = $lot['expiry'] ? new \DateTimeImmutable($lot['expiry']) : null;
                        $this->stock->move($product, $transfer->toWarehouse, $take, 'transfer_in', $transfer->reference, $reason, $user, $transfer->company, (float) $lot['cost'], 'stock_transfer', $transfer->id, 0.0, $line->variant, $lot['lot'], $expiry);
                        $lots[$i]['received'] = round($lot['received'] + $take, 3);
                        $remaining = round($remaining - $take, 3);
                    }
                    $line->shippedLots = $lots;
                } else {
                    $this->stock->move($product, $transfer->toWarehouse, $qty, 'transfer_in', $transfer->reference, $reason, $user, $transfer->company, $product->getValuationCost(), 'stock_transfer', $transfer->id, 0.0, $line->variant);
                }
                $line->quantityReceived = number_format((float) $line->quantityReceived + $qty, 3, '.', '');
                $any = true;
            }
            if (!$any) {
                throw new \DomainException('Saisissez au moins une quantité reçue.');
            }
            $transfer->status = $transfer->getInTransit() <= 0.0005 ? 'received' : 'partially_received';
            $this->em->flush();
        });
        $this->audit->log('update', 'stock_transfer', $transfer->id, sprintf('Transfert %s : réception enregistrée (%s)', $transfer->reference, $transfer->getStatusLabel()));
    }

    /** Clôture : le reliquat non reçu devient un écart (perte en transit), motif obligatoire. */
    public function close(StockTransfer $transfer, User $user, ?string $note): void
    {
        if (!in_array($transfer->status, ['shipped', 'partially_received', 'received'], true)) {
            throw new \DomainException('Seul un transfert expédié ou reçu peut être clôturé.');
        }
        $gap = $transfer->getInTransit();
        $note = $note !== null ? trim($note) : null;
        if ($gap > 0.0005 && ($note === null || $note === '')) {
            throw new \DomainException(sprintf('Il reste %s en transit : indiquez le motif de l’écart pour clôturer.', $gap));
        }
        $this->em->wrapInTransaction(function () use ($transfer, $note): void {
            foreach ($transfer->lines as $line) {
                $line->quantityLost = number_format(max(0.0, $line->getInTransit()) + (float) $line->quantityLost, 3, '.', '');
            }
            $transfer->status = 'closed';
            $transfer->closedAt = new \DateTimeImmutable();
            $transfer->closeNote = $note ?: null;
            $this->em->flush();
        });
        $this->audit->log('update', 'stock_transfer', $transfer->id, sprintf('Transfert %s clôturé%s', $transfer->reference, $gap > 0.0005 ? sprintf(' avec écart de %s', $gap) : ''), ['gap' => $gap, 'note' => $note]);
    }

    /** Stock en transit par article (toutes sociétés filtrées par l'appelant). */
    public function inTransitTotal(Company $company): float
    {
        $total = 0.0;
        foreach ($this->em->getRepository(StockTransfer::class)->findBy(['company' => $company, 'status' => ['shipped', 'partially_received']]) as $t) {
            $total += $t->getInTransit();
        }

        return round($total, 3);
    }
}
