<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockInventory;
use App\Entity\StockInventoryLine;
use App\Entity\StockLevel;
use App\Entity\User;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Inventaires : global, par famille ou tournant (sélection), gel optionnel des mouvements,
 * comptage en aveugle, double comptage au-delà d'un seuil d'écart, validation par un responsable
 * qui génère les mouvements de régularisation (écart = compté − stock théorique figé).
 */
class StockInventoryService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockService $stock,
        private readonly NumberGenerator $numbers,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * @param list<array{product: Product, variant: ?ProductVariant}> $selection articles pour le scope « selection »
     */
    public function open(Company $company, User $user, string $name, Warehouse $warehouse, string $scope, ?string $category, bool $blind, bool $freeze, float $threshold, array $selection = []): StockInventory
    {
        if (!isset(StockInventory::SCOPES[$scope])) {
            throw new \DomainException('Type d’inventaire invalide.');
        }
        if ($scope === 'category' && ($category === null || $category === '')) {
            throw new \DomainException('Choisissez la famille à inventorier.');
        }
        if ($scope === 'selection' && !$selection) {
            throw new \DomainException('Sélectionnez au moins un article.');
        }
        if ($threshold < 0 || $threshold > 100) {
            throw new \DomainException('Le seuil de double comptage doit être compris entre 0 et 100 %.');
        }
        // Un seul inventaire ouvert avec gel par dépôt.
        if ($freeze && $this->stock->isFrozen($warehouse)) {
            throw new \DomainException('Un inventaire avec gel des mouvements est déjà ouvert sur ce dépôt.');
        }

        $inventory = new StockInventory();
        $inventory->company = $company;
        $inventory->reference = $this->numbers->generate($company, 'inventory');
        $inventory->name = $name !== '' ? $name : 'Inventaire '.$warehouse->name;
        $inventory->warehouse = $warehouse;
        $inventory->scope = $scope;
        $inventory->category = $scope === 'category' ? $category : null;
        $inventory->blind = $blind;
        $inventory->freeze = $freeze;
        $inventory->recountThreshold = number_format($threshold, 2, '.', '');
        $inventory->createdBy = $user;

        /** @var array<string, array{product: Product, variant: ?ProductVariant}> $targets */
        $targets = [];
        if ($scope === 'selection') {
            foreach ($selection as $row) {
                $targets[$row['product']->id.'-'.($row['variant']?->id ?? 0)] = $row;
            }
        } else {
            $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'type' => 'stockable', 'active' => true], ['name' => 'ASC']);
            foreach ($products as $product) {
                if ($scope === 'category' && $product->category !== $category) {
                    continue;
                }
                if ($product->hasVariants && $product->getActiveVariants()) {
                    foreach ($product->getActiveVariants() as $variant) {
                        $targets[$product->id.'-'.$variant->id] = ['product' => $product, 'variant' => $variant];
                    }
                } else {
                    $targets[$product->id.'-0'] = ['product' => $product, 'variant' => null];
                }
            }
        }
        if (!$targets) {
            throw new \DomainException('Aucun article à inventorier pour ce périmètre.');
        }
        foreach ($targets as $t) {
            $level = $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $t['product'], 'warehouse' => $warehouse, 'variant' => $t['variant']]);
            $line = new StockInventoryLine();
            $line->inventory = $inventory;
            $line->product = $t['product'];
            $line->variant = $t['variant'];
            $line->theoretical = number_format($level ? $level->getQuantityFloat() : 0.0, 3, '.', '');
            $line->unitCost = number_format($t['variant'] && $t['variant']->purchaseCost !== null ? (float) $t['variant']->purchaseCost : $t['product']->getValuationCost(), 3, '.', '');
            $inventory->lines->add($line);
        }
        $this->em->persist($inventory);
        $this->em->flush();
        $this->audit->log('create', 'stock_inventory', $inventory->id, sprintf('Inventaire %s ouvert sur %s (%d ligne(s)%s%s)', $inventory->reference, $warehouse->name, count($targets), $blind ? ', aveugle' : '', $freeze ? ', gel' : ''));

        return $inventory;
    }

    /**
     * Enregistre les quantités saisies. Au 1er tour : count1 ; au second : count2 sur les lignes à recompter.
     *
     * @param array<int, string> $counts lineId => quantité ('' = non compté)
     */
    public function saveCounts(StockInventory $inventory, array $counts): int
    {
        if (!in_array($inventory->status, ['counting', 'recount'], true)) {
            throw new \DomainException('Cet inventaire n’accepte plus de saisie.');
        }
        $saved = 0;
        foreach ($inventory->lines as $line) {
            if (!array_key_exists($line->id, $counts)) {
                continue;
            }
            $raw = trim(str_replace(',', '.', (string) $counts[$line->id]));
            if ($inventory->status === 'recount' && !$line->needsRecount) {
                continue;
            }
            if ($raw === '') {
                continue;
            }
            if (!is_numeric($raw) || (float) $raw < 0) {
                throw new \DomainException(sprintf('Quantité invalide pour « %s ».', $line->getLabel()));
            }
            $value = number_format((float) $raw, 3, '.', '');
            if ($inventory->status === 'counting') {
                $line->count1 = $value;
            } else {
                $line->count2 = $value;
            }
            ++$saved;
        }
        $this->em->flush();

        return $saved;
    }

    /** Termine le tour courant : détermine les lignes à recompter ou passe en revue. */
    public function finishCount(StockInventory $inventory): void
    {
        if ($inventory->status === 'counting') {
            $missing = 0;
            foreach ($inventory->lines as $line) {
                if ($line->count1 === null) {
                    ++$missing;
                }
            }
            if ($missing > 0) {
                throw new \DomainException(sprintf('%d ligne(s) n’ont pas été comptées (saisissez 0 si le stock est vide).', $missing));
            }
            $threshold = (float) $inventory->recountThreshold;
            $recount = 0;
            foreach ($inventory->lines as $line) {
                $theo = (float) $line->theoretical;
                $gap = abs((float) $line->count1 - $theo);
                $pct = $gap / max(abs($theo), 1.0) * 100;
                $line->needsRecount = $gap > 0.0005 && $pct > $threshold;
                $recount += $line->needsRecount ? 1 : 0;
            }
            $inventory->status = $recount > 0 ? 'recount' : 'review';
        } elseif ($inventory->status === 'recount') {
            foreach ($inventory->lines as $line) {
                if ($line->needsRecount && $line->count2 === null) {
                    throw new \DomainException(sprintf('Second comptage manquant pour « %s ».', $line->getLabel()));
                }
            }
            $inventory->status = 'review';
        } else {
            throw new \DomainException('Aucun comptage en cours.');
        }
        $this->em->flush();
        $this->audit->log('update', 'stock_inventory', $inventory->id, sprintf('Inventaire %s : %s', $inventory->reference, $inventory->getStatusLabel()));
    }

    /** Validation par un responsable : génère les régularisations et lève le gel. */
    public function validate(StockInventory $inventory, User $user): int
    {
        if ($inventory->status !== 'review') {
            throw new \DomainException('L’inventaire doit être en revue (comptage terminé) pour être validé.');
        }
        $moves = 0;
        $gapValue = 0.0;
        $this->em->wrapInTransaction(function () use ($inventory, $user, &$moves, &$gapValue): void {
            foreach ($inventory->lines as $line) {
                $gap = $line->getGap();
                if ($gap === null || abs($gap) < 0.0005) {
                    continue;
                }
                $gapValue += $gap * (float) $line->unitCost;
                $movement = $this->stock->move(
                    $line->product,
                    $inventory->warehouse,
                    $gap,
                    'adjustment',
                    $inventory->reference,
                    'Régularisation inventaire '.$inventory->reference,
                    $user,
                    $inventory->company,
                    (float) $line->unitCost,
                    'inventory',
                    $inventory->id,
                    0.0,
                    $line->variant
                );
                $moves += $movement ? 1 : 0;
            }
            $inventory->status = 'validated';
            $inventory->validatedBy = $user;
            $inventory->validatedAt = new \DateTimeImmutable();
            $inventory->gapValue = number_format($gapValue, 3, '.', '');
            $this->em->flush();
        });
        $this->audit->log('update', 'stock_inventory', $inventory->id, sprintf('Inventaire %s validé : %d régularisation(s), écart valorisé %s', $inventory->reference, $moves, number_format($gapValue, 2, '.', '')), ['movements' => $moves, 'gap_value' => $gapValue]);

        return $moves;
    }

    public function cancel(StockInventory $inventory, User $user): void
    {
        if (!$inventory->isOpen()) {
            throw new \DomainException('Seul un inventaire ouvert peut être annulé.');
        }
        $inventory->status = 'cancelled';
        $this->em->flush();
        $this->audit->log('update', 'stock_inventory', $inventory->id, sprintf('Inventaire %s annulé', $inventory->reference));
    }
}
