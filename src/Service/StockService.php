<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

class StockService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditService $audit,
        private readonly NumberGenerator $numbers,
        private readonly LocationService $locations,
        private readonly SerialService $serials,
    ) {
    }

    public function getLevel(Product $product, Warehouse $warehouse, bool $create = false, ?ProductVariant $variant = null): ?StockLevel
    {
        $level = $this->em->getRepository(StockLevel::class)->findOneBy([
            'product' => $product,
            'warehouse' => $warehouse,
            'variant' => $variant,
        ]);
        if (!$level) {
            // Ligne créée plus tôt dans la même unité de travail mais pas encore flushée :
            // évite d'en créer un doublon (violation de la contrainte d'unicité au flush).
            foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
                if ($pending instanceof StockLevel
                    && $pending->product === $product
                    && $pending->warehouse === $warehouse
                    && $pending->variant === $variant) {
                    return $pending;
                }
            }
        }
        if (!$level && $create) {
            $level = new StockLevel();
            $level->product = $product;
            $level->warehouse = $warehouse;
            $level->variant = $variant;
            $this->em->persist($level);
        }

        return $level;
    }

    public function getAvailable(Product $product, Warehouse $warehouse, ?ProductVariant $variant = null): float
    {
        $level = $this->getLevel($product, $warehouse, false, $variant);

        return $level ? $level->getAvailable() : 0.0;
    }

    public function getPhysical(Product $product, Warehouse $warehouse, ?ProductVariant $variant = null): float
    {
        $level = $this->getLevel($product, $warehouse, false, $variant);

        return $level ? $level->getQuantityFloat() : 0.0;
    }

    public function getReserved(Product $product, Warehouse $warehouse, ?ProductVariant $variant = null): float
    {
        $level = $this->getLevel($product, $warehouse, false, $variant);

        return $level ? $level->getReservedFloat() : 0.0;
    }

    public function getTotalPhysical(Product $product, ?ProductVariant $variant = null): float
    {
        $qb = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(l.quantity), 0)')
            ->from(StockLevel::class, 'l')
            ->andWhere('l.product = :product')
            ->setParameter('product', $product);
        if ($variant !== null) {
            $qb->andWhere('l.variant = :variant')->setParameter('variant', $variant);
        }
        $total = (float) $qb->getQuery()->getSingleScalarResult() + $this->pendingQuantity($product, $variant);

        return round($total, 3);
    }

    /**
     * Quantités déjà modifiées en mémoire mais pas encore enregistrées (autre ligne du même document, par exemple) :
     * sans elles, le CUMP d'une seconde entrée du même article serait calculé sur un stock périmé.
     */
    private function pendingQuantity(Product $product, ?ProductVariant $variant): float
    {
        $uow = $this->em->getUnitOfWork();
        $delta = 0.0;
        $matches = static fn (StockLevel $l): bool => $l->product === $product && ($variant === null || $l->variant === $variant);
        foreach ($uow->getScheduledEntityInsertions() as $e) {
            if ($e instanceof StockLevel && $matches($e)) {
                $delta += (float) $e->quantity;
            }
        }
        foreach ($uow->getIdentityMap()[StockLevel::class] ?? [] as $l) {
            if ($l instanceof StockLevel && $matches($l) && !$uow->isScheduledForInsert($l)) {
                $orig = $uow->getOriginalEntityData($l)['quantity'] ?? null;
                if ($orig !== null) {
                    $delta += (float) $l->quantity - (float) $orig;
                }
            }
        }

        return $delta;
    }

    public function getTotalAvailable(Product $product, ?ProductVariant $variant = null): float
    {
        $qb = $this->em->createQueryBuilder()
            ->select('l')
            ->from(StockLevel::class, 'l')
            ->andWhere('l.product = :product')
            ->setParameter('product', $product);
        if ($variant !== null) {
            $qb->andWhere('l.variant = :variant')->setParameter('variant', $variant);
        }
        $total = 0.0;
        /** @var StockLevel $level */
        foreach ($qb->getQuery()->getResult() as $level) {
            $total += $level->getAvailable();
        }

        return round($total, 3);
    }

    /**
     * Enregistre un mouvement et met à jour le niveau de stock (et les lots / CUMP le cas échéant).
     * $signedQuantity > 0 : entrée ; < 0 : sortie.
     */
    public function move(
        Product $product,
        Warehouse $warehouse,
        float $signedQuantity,
        string $type,
        ?string $reference,
        ?string $reason,
        ?User $user,
        ?Company $company = null,
        ?float $unitCost = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        float $releaseReserved = 0.0,
        ?ProductVariant $variant = null,
        ?string $lotNumber = null,
        ?\DateTimeImmutable $expiryDate = null,
        ?StockLot $specificLot = null,
    ): ?StockMovement {
        if (!$product->isStockable()) {
            return null;
        }
        if (abs($signedQuantity) < 0.0005) {
            return null;
        }
        $company ??= $product->company;
        // Gel des mouvements pendant un inventaire (sauf les régularisations issues de l'inventaire lui-même).
        if (!($type === 'adjustment' && $sourceType === 'inventory') && $this->isFrozen($warehouse)) {
            throw new \DomainException(sprintf('Le dépôt « %s » est gelé par un inventaire en cours : aucun mouvement n’est autorisé.', $warehouse->name));
        }
        $level = $this->getLevel($product, $warehouse, true, $variant);
        $baseCost = $unitCost ?? $product->getValuationCost();
        $tracked = $product->usesLots();

        if ($signedQuantity < 0) {
            $needed = abs($signedQuantity);
            // Une régularisation d'inventaire constate le stock physique réel : les réservations ne la bloquent pas
            // (elles peuvent alors dépasser le stock, ce que les contrôles de disponibilité signaleront ensuite).
            $available = $type === 'adjustment' ? $level->getQuantityFloat() - (float) $level->blocked : $level->getAvailable() + $releaseReserved;
            // Stock négatif : possible uniquement si la société l'autorise et hors suivi par lot.
            $negativeAllowed = $company?->allowNegativeStock === true && !$tracked;
            if (!$negativeAllowed && $available + 0.0005 < $needed) {
                throw new \DomainException(sprintf(
                    'Stock insuffisant pour « %s »%s dans « %s » : disponible %.2f, demandé %.2f.',
                    $product->name,
                    $variant ? ' ('.$variant->getLabel().')' : '',
                    $warehouse->name,
                    max(0, $available),
                    $needed
                ));
            }

            // Planifie la consommation FIFO des lots avant toute mutation.
            /** @var list<array{lot: StockLot, quantity: float}> $consumptions */
            $consumptions = [];
            if ($tracked) {
                $lots = $this->findLotsForConsumption($product, $variant, $warehouse, $specificLot);
                $remaining = $needed;
                foreach ($lots as $lot) {
                    if ($remaining <= 0.0005) {
                        break;
                    }
                    if ($lot->getFreeQuantity() <= 0.0005) {
                        continue;
                    }
                    $take = min($lot->getFreeQuantity(), $remaining);
                    $consumptions[] = ['lot' => $lot, 'quantity' => round($take, 3)];
                    $remaining = round($remaining - $take, 3);
                }
                if ($remaining > 0.0005) {
                    throw new \DomainException(sprintf(
                        'Lots insuffisants pour « %s »%s dans « %s » : reste %.2f non couvert.',
                        $product->name,
                        $variant ? ' ('.$variant->getLabel().')' : '',
                        $warehouse->name,
                        $remaining
                    ));
                }
            }

            $this->locations->consume($product, $variant, $warehouse, $needed, $level->getQuantityFloat());
            $release = min($level->getReservedFloat(), $releaseReserved);
            $level->reserved = number_format(max(0, $level->getReservedFloat() - $release), 3, '.', '');
            $level->quantity = number_format($level->getQuantityFloat() + $signedQuantity, 3, '.', '');

            if ($tracked) {
                $first = null;
                foreach ($consumptions as $consumption) {
                    $lot = $consumption['lot'];
                    $take = $consumption['quantity'];
                    $lot->quantity = number_format(max(0, $lot->getQuantityFloat() - $take), 3, '.', '');
                    if ($product->tracking === 'serial') {
                        $this->serials->markOut($product, $lot, $type, $sourceType, $sourceId);
                    }
                    $movement = $this->createMovement(
                        $company,
                        $product,
                        $variant,
                        $warehouse,
                        $lot,
                        -$take,
                        $type,
                        $reference,
                        $reason,
                        $user,
                        (float) $lot->unitCost,
                        $sourceType,
                        $sourceId
                    );
                    $first ??= $movement;
                }

                return $first;
            }

            return $this->createMovement(
                $company,
                $product,
                $variant,
                $warehouse,
                null,
                $signedQuantity,
                $type,
                $reference,
                $reason,
                $user,
                $baseCost,
                $sourceType,
                $sourceId
            );
        }

        // Numéros de série : une entrée de N unités = N numéros individuels (un lot d'une unité chacun).
        if ($product->tracking === 'serial') {
            $list = $this->serials->parse($lotNumber);
            if ($list && (count($list) > 1 || abs($signedQuantity - round($signedQuantity)) > 0.0005 || $signedQuantity > 1.0005)) {
                if (abs($signedQuantity - round($signedQuantity)) > 0.0005 || count($list) !== (int) round($signedQuantity)) {
                    throw new \DomainException(sprintf('« %s » : saisissez exactement %s numéro(s) de série distincts (reçu : %d).', $product->name, rtrim(rtrim(number_format($signedQuantity, 3, '.', ''), '0'), '.'), count($list)));
                }
                $first = null;
                foreach ($list as $sn) {
                    $m = $this->move($product, $warehouse, 1.0, $type, $reference, $reason, $user, $company, $unitCost, $sourceType, $sourceId, 0.0, $variant, $sn, $expiryDate, null);
                    $first ??= $m;
                }

                return $first;
            }
            if (!$list && ($signedQuantity > 1.0005 || abs($signedQuantity - round($signedQuantity)) > 0.0005)) {
                // Sans numéros saisis (réception documentaire, retour…) : numéros générés automatiquement.
                $first = null;
                for ($i = 0, $n = (int) round($signedQuantity); $i < $n; ++$i) {
                    $m = $this->move($product, $warehouse, 1.0, $type, $reference, $reason, $user, $company, $unitCost, $sourceType, $sourceId, 0.0, $variant, $this->generateLotNumber($company, $product), $expiryDate, null);
                    $first ??= $m;
                }

                return $first;
            }
        }

        // Entrée en stock : calcul du CUMP avant mutation.
        $qtyBefore = $this->getTotalPhysical($product);
        $avgBefore = (float) $product->avgCost;
        if ($avgBefore <= 0 && $qtyBefore > 0) {
            $avgBefore = (float) $product->purchaseCost;
        }
        $level->quantity = number_format($level->getQuantityFloat() + $signedQuantity, 3, '.', '');

        $lot = null;
        $movementLot = null;
        if ($tracked) {
            $lot = $specificLot;
            $resolvedLotNumber = $lotNumber !== null && trim($lotNumber) !== '' ? trim($lotNumber) : ($lot?->lotNumber ?? null);
            if ($lot === null && $resolvedLotNumber !== null) {
                $lot = $this->em->getRepository(StockLot::class)->findOneBy([
                    'company' => $company,
                    'product' => $product,
                    'variant' => $variant,
                    'warehouse' => $warehouse,
                    'lotNumber' => $resolvedLotNumber,
                ]);
            }
            if ($lot === null) {
                $lot = new StockLot();
                $lot->company = $company;
                $lot->product = $product;
                $lot->variant = $variant;
                $lot->warehouse = $warehouse;
                $lot->lotNumber = $resolvedLotNumber ?? $this->generateLotNumber($company, $product);
                $lot->expiryDate = $expiryDate;
                $lot->unitCost = number_format($baseCost, 3, '.', '');
                $lot->quantity = '0.000';
                $lot->initialQuantity = '0.000';
                $lot->sourceType = $sourceType;
                $lot->sourceId = $sourceId;
                $lot->receivedAt = new \DateTimeImmutable();
                $this->em->persist($lot);
            } else {
                if ($expiryDate !== null) {
                    $lot->expiryDate = $expiryDate;
                }
                if ($specificLot === null && $unitCost !== null) {
                    $oldQty = $lot->getQuantityFloat();
                    $newQty = $oldQty + $signedQuantity;
                    $lotCost = $newQty > 0 ? (($oldQty * (float) $lot->unitCost) + ($signedQuantity * $unitCost)) / $newQty : $unitCost;
                    $lot->unitCost = number_format($lotCost, 3, '.', '');
                }
            }
            $lot->quantity = number_format($lot->getQuantityFloat() + $signedQuantity, 3, '.', '');
            $lot->initialQuantity = number_format($lot->initialQuantity !== null ? ((float) $lot->initialQuantity + $signedQuantity) : $lot->getQuantityFloat(), 3, '.', '');
            $movementLot = $lot;
            $baseCost = (float) $lot->unitCost;
            if ($product->tracking === 'serial') {
                $this->serials->markIn($product, $lot, $warehouse);
            }
        }

        $isTransferIn = $type === 'transfer_in';
        if ($product->valuationMethod === 'cump' && !$isTransferIn) {
            $cost = $unitCost ?? $baseCost;
            $qtyAfter = $qtyBefore + $signedQuantity;
            if ($qtyAfter > 0.0005) {
                $newAvg = (($qtyBefore * $avgBefore) + ($signedQuantity * $cost)) / $qtyAfter;
                $product->avgCost = number_format(max(0, $newAvg), 3, '.', '');
            } else {
                $product->avgCost = number_format(max(0, $cost), 3, '.', '');
            }
        }

        return $this->createMovement(
            $company,
            $product,
            $variant,
            $warehouse,
            $movementLot,
            $signedQuantity,
            $type,
            $reference,
            $reason,
            $user,
            $baseCost,
            $sourceType,
            $sourceId
        );
    }

    /**
     * @return list<StockLot>
     */
    public function findLotsForConsumption(Product $product, ?ProductVariant $variant, Warehouse $warehouse, ?StockLot $specificLot = null): array
    {
        if ($specificLot !== null) {
            return [$specificLot];
        }
        $qb = $this->em->createQueryBuilder()
            ->select('l')
            ->from(StockLot::class, 'l')
            ->andWhere('l.product = :product')
            ->andWhere('l.warehouse = :warehouse')
            ->andWhere('l.quantity > 0')
            ->setParameter('product', $product)
            ->setParameter('warehouse', $warehouse)
            ->orderBy('CASE WHEN l.expiryDate IS NULL THEN 1 ELSE 0 END', 'ASC')
            ->addOrderBy('l.expiryDate', 'ASC')
            ->addOrderBy('l.receivedAt', 'ASC')
            ->addOrderBy('l.id', 'ASC');
        if ($variant !== null) {
            $qb->andWhere('l.variant = :variant')->setParameter('variant', $variant);
        } else {
            $qb->andWhere('l.variant IS NULL');
        }

        return $qb->getQuery()->getResult();
    }

    private function generateLotNumber(Company $company, Product $product): string
    {
        for ($i = 0; $i < 20; $i++) {
            $candidate = sprintf('LOT-%s-%s', (new \DateTimeImmutable())->format('Ymd'), strtoupper(bin2hex(random_bytes(3))));
            $existing = $this->em->getRepository(StockLot::class)->findOneBy([
                'company' => $company,
                'product' => $product,
                'lotNumber' => $candidate,
            ]);
            if (!$existing) {
                return $candidate;
            }
        }

        return 'LOT-'.(new \DateTimeImmutable())->format('YmdHis');
    }

    private function createMovement(
        Company $company,
        Product $product,
        ?ProductVariant $variant,
        Warehouse $warehouse,
        ?StockLot $lot,
        float $signedQuantity,
        string $type,
        ?string $reference,
        ?string $reason,
        ?User $user,
        float $unitCost,
        ?string $sourceType,
        ?int $sourceId,
    ): StockMovement {
        $movement = new StockMovement();
        $movement->company = $company;
        $movement->product = $product;
        $movement->variant = $variant;
        $movement->lot = $lot;
        $movement->warehouse = $warehouse;
        $movement->type = $type;
        $movement->quantity = number_format($signedQuantity, 3, '.', '');
        $movement->unitCost = number_format($unitCost, 3, '.', '');
        $movement->reference = $reference;
        $movement->reason = $reason;
        $movement->sourceType = $sourceType;
        $movement->sourceId = $sourceId;
        $movement->createdBy = $user;
        $this->em->persist($movement);

        return $movement;
    }

    /**
     * Réceptionne une entrée de stock (avec lot, péremption et variante éventuels).
     *
     * @param array<string, mixed> $data
     */
    public function receive(Company $company, Product $product, Warehouse $warehouse, User $user, array $data): StockMovement
    {
        if (!$product->isStockable()) {
            throw new \DomainException('Seul un article stockable peut être réceptionné.');
        }
        if ($product->company?->id !== $company->id || $warehouse->company?->id !== $company->id) {
            throw new \DomainException('Article ou dépôt hors de la société active.');
        }
        $quantity = (float) str_replace(',', '.', (string) ($data['quantity'] ?? 0));
        if ($quantity <= 0) {
            throw new \DomainException('La quantité réceptionnée doit être supérieure à zéro.');
        }
        $variant = null;
        if (!empty($data['variant_id'])) {
            $variant = $this->em->getRepository(ProductVariant::class)->find((int) $data['variant_id']);
            if (!$variant || $variant->product?->id !== $product->id) {
                throw new \DomainException('Variante invalide pour cet article.');
            }
        }
        $cost = isset($data['unit_cost']) && $data['unit_cost'] !== ''
            ? (float) str_replace(',', '.', (string) $data['unit_cost'])
            : (float) ($product->purchaseCost ?: $product->avgCost);
        if ($cost < 0) {
            throw new \DomainException('Le coût unitaire ne peut pas être négatif.');
        }
        $lotNumber = trim((string) ($data['lot_number'] ?? ''));
        if ($product->usesLots() && $lotNumber === '') {
            throw new \DomainException('Un numéro de lot ou de série est obligatoire pour cet article.');
        }
        $expiryDate = null;
        $rawExpiry = trim((string) ($data['expiry_date'] ?? ''));
        if ($rawExpiry !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawExpiry);
            if (!$parsed instanceof \DateTimeImmutable) {
                throw new \DomainException('Date de péremption invalide.');
            }
            $expiryDate = $parsed;
        }
        $reference = trim((string) ($data['reference'] ?? ''));
        $reference = $reference !== '' ? $reference : 'REC-LOT-'.(new \DateTimeImmutable())->format('Ymd-His');
        $reason = trim((string) ($data['reason'] ?? ''));

        $movement = $this->move(
            $product,
            $warehouse,
            $quantity,
            'receipt',
            $reference,
            $reason !== '' ? $reason : 'Réception de stock',
            $user,
            $company,
            $cost,
            'stock_receipt',
            null,
            0.0,
            $variant,
            $product->usesLots() ? $lotNumber : null,
            $expiryDate
        );
        $this->em->flush();
        $this->audit->log('stock', 'product', $product->id, sprintf(
            'Entrée de stock %s : %s × %s%s%s',
            $reference,
            rtrim(rtrim(number_format($quantity, 3, ',', ' '), '0'), ','),
            $product->name,
            $variant ? ' ('.$variant->getLabel().')' : '',
            $product->usesLots() ? ' — lot '.$lotNumber : ''
        ), [
            'product' => $product->sku,
            'warehouse' => $warehouse->code,
            'quantity' => $quantity,
            'unit_cost' => $cost,
            'lot' => $lotNumber ?: null,
            'expiry_date' => $expiryDate?->format('Y-m-d'),
            'variant' => $variant?->sku,
        ], $user, $company);

        return $movement;
    }

    /** Réserve une quantité disponible (sans mouvement de stock). */
    public function reserve(Product $product, Warehouse $warehouse, float $quantity, ?ProductVariant $variant = null): float
    {
        if (!$product->isStockable() || $quantity <= 0) {
            return 0.0;
        }
        $level = $this->getLevel($product, $warehouse, true, $variant);
        $available = $level->getAvailable();
        $reserved = min($quantity, max(0, $available));
        if ($reserved <= 0) {
            return 0.0;
        }
        $level->reserved = number_format($level->getReservedFloat() + $reserved, 3, '.', '');

        return round($reserved, 3);
    }

    /** Un inventaire ouvert avec gel des mouvements bloque le dépôt. */
    public function isFrozen(Warehouse $warehouse): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(i.id)')->from(\App\Entity\StockInventory::class, 'i')
            ->andWhere('i.warehouse = :w')->andWhere('i.freeze = true')->andWhere("i.status IN ('counting','recount','review')")
            ->setParameter('w', $warehouse)->getQuery()->getSingleScalarResult() > 0;
    }

    /** Libère une réservation existante. */
    public function releaseReservation(Product $product, Warehouse $warehouse, float $quantity, ?ProductVariant $variant = null): void
    {
        if (!$product->isStockable() || $quantity <= 0) {
            return;
        }
        $level = $this->getLevel($product, $warehouse, false, $variant);
        if ($level) {
            $level->reserved = number_format(max(0, $level->getReservedFloat() - $quantity), 3, '.', '');
        }
    }

    /** Ajustement d'inventaire : la quantité comptée devient le stock physique. */
    public function adjustInventory(Product $product, Warehouse $warehouse, float $countedQty, string $reason, User $user, ?ProductVariant $variant = null): ?StockMovement
    {
        $level = $this->getLevel($product, $warehouse, true, $variant);
        $diff = round($countedQty - $level->getQuantityFloat(), 3);
        if (abs($diff) < 0.0005) {
            return null;
        }
        $movement = $this->move(
            $product,
            $warehouse,
            $diff,
            'adjustment',
            null,
            $reason !== '' ? $reason : 'Ajustement d’inventaire',
            $user,
            $product->company,
            $product->getValuationCost(),
            'adjustment',
            null,
            0.0,
            $variant
        );
        $this->em->flush();
        $this->audit->log('stock', 'product', $product->id, sprintf('Ajustement d’inventaire : %s → %s (%s)', $level->getQuantityFloat(), $countedQty, $product->name), [
            'product' => $product->sku,
            'warehouse' => $warehouse->code,
            'difference' => $diff,
            'reason' => $reason,
            'variant' => $variant?->sku,
        ]);

        return $movement;
    }

    /** Transfert immédiat entre deux dépôts, tracé par deux mouvements liés. */
    public function transfer(Product $product, Warehouse $from, Warehouse $to, float $quantity, ?string $reason, User $user, ?ProductVariant $variant = null): string
    {
        if ($from->id === $to->id) {
            throw new \DomainException('Le dépôt de destination doit être différent du dépôt source.');
        }
        if ($quantity <= 0) {
            throw new \DomainException('La quantité à transférer doit être supérieure à zéro.');
        }
        $company = $product->company;
        $reference = $this->numbers->generate($company, 'transfer');
        $reason ??= 'Transfert inter-dépôts';
        $cost = $product->getValuationCost();

        if ($product->usesLots()) {
            // Capture les lots FIFO avant sortie pour les recréer à l'identique dans le dépôt cible.
            $lots = $this->findLotsForConsumption($product, $variant, $from);
            $remaining = $quantity;
            $plan = [];
            foreach ($lots as $lot) {
                if ($remaining <= 0.0005) {
                    break;
                }
                $take = min($lot->getFreeQuantity(), $remaining);
                if ($take > 0.0005) {
                    $plan[] = ['lot' => $lot, 'quantity' => round($take, 3)];
                    $remaining = round($remaining - $take, 3);
                }
            }
            if ($remaining > 0.0005) {
                throw new \DomainException(sprintf('Lots insuffisants pour transférer « %s ».', $product->name));
            }
            $this->move($product, $from, -$quantity, 'transfer_out', $reference, $reason.' — vers '.$to->name, $user, $company, $cost, 'transfer', null, 0.0, $variant);
            foreach ($plan as $row) {
                /** @var StockLot $lot */
                $lot = $row['lot'];
                $this->move(
                    $product,
                    $to,
                    $row['quantity'],
                    'transfer_in',
                    $reference,
                    $reason.' — depuis '.$from->name,
                    $user,
                    $company,
                    (float) $lot->unitCost,
                    'transfer',
                    null,
                    0.0,
                    $variant,
                    $lot->lotNumber,
                    $lot->expiryDate
                );
            }
        } else {
            $this->move($product, $from, -$quantity, 'transfer_out', $reference, $reason.' — vers '.$to->name, $user, $company, $cost, 'transfer', null, 0.0, $variant);
            $this->move($product, $to, $quantity, 'transfer_in', $reference, $reason.' — depuis '.$from->name, $user, $company, $cost, 'transfer', null, 0.0, $variant);
        }
        $this->em->flush();
        $this->audit->log('stock', 'stock_transfer', null, sprintf('Transfert %s : %s × %s de %s vers %s', $reference, $quantity, $product->name, $from->name, $to->name), [
            'reference' => $reference,
            'product' => $product->sku,
            'variant' => $variant?->sku,
            'from' => $from->code,
            'to' => $to->code,
            'quantity' => $quantity,
        ]);

        return $reference;
    }
}
