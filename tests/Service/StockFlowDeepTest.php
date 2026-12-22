<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\StockInventoryService;
use App\Service\StockService;
use App\Service\StockTransferService;
use App\Tests\DatabaseTestCase;

/** Test approfondi des flux de stock : transferts inter-dépôts (workflow, transit, écarts) et inventaires (comptage, double comptage, gel, validation). */
class StockFlowDeepTest extends DatabaseTestCase
{
    private StockService $stock;
    private StockTransferService $transfers;
    private StockInventoryService $inventories;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stock = self::getContainer()->get(StockService::class);
        $this->transfers = self::getContainer()->get(StockTransferService::class);
        $this->inventories = self::getContainer()->get(StockInventoryService::class);
    }

    private function user(object $c, string $email, string $role): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = $email;
        $u->password = 'x';
        $u->company = $c;
        $u->role = $role;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = $role;
        $this->em->persist($m);

        return $u;
    }

    /** @return array{0: \App\Entity\Company, 1: Warehouse, 2: Warehouse, 3: Product, 4: User, 5: User} */
    private function world(float $qty = 10): array
    {
        $c = $this->company();
        $a = $this->warehouse($c, 'A');
        $b = $this->warehouse($c, 'B');
        $p = $this->product($c);
        $maker = $this->user($c, 'maker@t.io', 'stock');
        $boss = $this->user($c, 'boss@t.io', 'direction');
        $this->em->flush();
        $this->stock->move($p, $a, $qty, 'receipt', 'R', null, $maker, $c, 10.0);
        $this->em->flush();

        return [$c, $a, $b, $p, $maker, $boss];
    }

    private function newTransfer(array $w, float $q = 6): \App\Entity\StockTransfer
    {
        [$c, $a, $b, $p, $maker] = $w;

        return $this->transfers->create($c, $maker, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => $q]], 'Réappro');
    }

    private function toPrepared(\App\Entity\StockTransfer $t, User $validator): void
    {
        $this->transfers->transition($t, 'requested', $t->createdBy);
        $this->transfers->transition($t, 'validated', $validator);
        $this->transfers->transition($t, 'prepared', $validator);
    }

    public function testTransferCreationValidations(): void
    {
        [$c, $a, $b, $p, $maker] = $this->world();
        foreach ([
            fn () => $this->transfers->create($c, $maker, $a, $a, [['product' => $p, 'variant' => null, 'quantity' => 1]], null),
            fn () => $this->transfers->create($c, $maker, $a, $b, [], null),
            fn () => $this->transfers->create($c, $maker, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => 0]], null),
            fn () => $this->transfers->create($c, $maker, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => 1], ['product' => $p, 'variant' => null, 'quantity' => 2]], null),
        ] as $call) {
            try {
                $call();
                $this->fail('refus attendu');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSeparationOfDutiesAndIllegalTransitions(): void
    {
        $w = $this->world();
        [, , , , $maker, $boss] = $w;
        $t = $this->newTransfer($w);
        foreach (['validated', 'prepared', 'shipped'] as $bad) {
            try {
                $this->transfers->transition($t, $bad, $maker);
                $this->fail("brouillon → $bad impossible");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->transfers->transition($t, 'requested', $maker);
        try {
            $this->transfers->transition($t, 'validated', $maker);
            $this->fail('le demandeur ne peut pas valider');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Séparation', $e->getMessage());
        }
        $this->transfers->transition($t, 'validated', $boss);
        $this->assertSame('validated', $t->status);
        $this->assertSame($boss->id, $t->validatedBy->id);
    }

    public function testDirectionMayValidateOwnTransfer(): void
    {
        $w = $this->world();
        [$c, $a, $b, $p, , $boss] = $w;
        $t = $this->transfers->create($c, $boss, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => 2]], null);
        $this->transfers->transition($t, 'requested', $boss);
        $this->transfers->transition($t, 'validated', $boss);
        $this->assertSame('validated', $t->status);
    }

    public function testValidationReservesSourceAndCancelReleasesIt(): void
    {
        $w = $this->world(10);
        [, $a, , $p, $maker, $boss] = $w;
        $t = $this->newTransfer($w, 6);
        $this->transfers->transition($t, 'requested', $maker);
        $this->transfers->transition($t, 'validated', $boss);
        $this->assertEqualsWithDelta(4.0, $this->stock->getAvailable($p, $a), 0.0005);
        $this->assertEqualsWithDelta(10.0, $this->stock->getPhysical($p, $a), 0.0005, 'pas encore sorti');
        $this->transfers->transition($t, 'cancelled', $boss);
        $this->assertEqualsWithDelta(10.0, $this->stock->getAvailable($p, $a), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getReserved($p, $a), 0.0005);
    }

    public function testValidationFailsAllOrNothingWhenStockIsShort(): void
    {
        [$c, $a, $b, $p, $maker, $boss] = $this->world(10);
        $q = $this->product($c, 'P2');
        $this->em->flush();
        $this->stock->move($q, $a, 1, 'receipt', 'R', null, $maker, $c);
        $this->em->flush();
        $t = $this->transfers->create($c, $maker, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => 5], ['product' => $q, 'variant' => null, 'quantity' => 3]], null);
        $this->transfers->transition($t, 'requested', $maker);
        try {
            $this->transfers->transition($t, 'validated', $boss);
            $this->fail('P2 insuffisant');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('requested', $t->status, 'statut inchangé');
        $this->assertEqualsWithDelta(10.0, $this->stock->getAvailable($p, $a), 0.0005, 'réservation de P1 annulée');
    }

    public function testSecondTransferCannotReserveWhatTheFirstOneReserved(): void
    {
        $w = $this->world(10);
        [, , , , $maker, $boss] = $w;
        $t1 = $this->newTransfer($w, 8);
        $t2 = $this->newTransfer($w, 5);
        $this->transfers->transition($t1, 'requested', $maker);
        $this->transfers->transition($t1, 'validated', $boss);
        $this->transfers->transition($t2, 'requested', $maker);
        $this->expectException(\DomainException::class);
        $this->transfers->transition($t2, 'validated', $boss);
    }

    public function testFullShipAndReceiveCycleConservesStockAndCost(): void
    {
        $w = $this->world(10);
        [$c, $a, $b, $p, $maker, $boss] = $w;
        $t = $this->newTransfer($w, 6);
        $this->toPrepared($t, $boss);
        $this->transfers->ship($t, $maker);
        $this->assertSame('shipped', $t->status);
        $this->assertEqualsWithDelta(4.0, $this->stock->getPhysical($p, $a), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getReserved($p, $a), 0.0005, 'réservation consommée');
        $this->assertEqualsWithDelta(6.0, $this->transfers->inTransitTotal($c), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getPhysical($p, $b), 0.0005, 'rien à destination tant que non reçu');
        $line = $t->lines->first();
        $this->transfers->receive($t, $maker, [$line->id => 6]);
        $this->assertSame('received', $t->status);
        $this->assertEqualsWithDelta(6.0, $this->stock->getPhysical($p, $b), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->transfers->inTransitTotal($c), 0.0005);
        $this->assertEqualsWithDelta(10.0, $this->stock->getTotalPhysical($p), 0.0005);
        $this->transfers->close($t, $maker, null);
        $this->assertSame('closed', $t->status);
    }

    public function testPartialReceptionOverReceptionAndLossOnClose(): void
    {
        $w = $this->world(10);
        [$c, $a, $b, $p, $maker, $boss] = $w;
        $t = $this->newTransfer($w, 6);
        $this->toPrepared($t, $boss);
        $this->transfers->ship($t, $maker);
        $line = $t->lines->first();
        $this->transfers->receive($t, $maker, [$line->id => 4]);
        $this->assertSame('partially_received', $t->status);
        $this->assertEqualsWithDelta(2.0, $this->transfers->inTransitTotal($c), 0.0005);
        try {
            $this->transfers->receive($t, $maker, [$line->id => 3]);
            $this->fail('plus que le restant en transit');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->transfers->receive($t, $maker, [$line->id => 0]);
            $this->fail('aucune quantité saisie');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->transfers->close($t, $maker, '  ');
            $this->fail('motif obligatoire pour un écart');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->transfers->close($t, $maker, 'Colis perdu');
        $this->assertSame('closed', $t->status);
        $this->assertEqualsWithDelta(2.0, (float) $line->quantityLost, 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->transfers->inTransitTotal($c), 0.0005);
        $this->assertEqualsWithDelta(8.0, $this->stock->getTotalPhysical($p), 0.0005, '2 unités perdues en transit');
        try {
            $this->transfers->receive($t, $maker, [$line->id => 1]);
            $this->fail('transfert clos');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testPartialShipmentReleasesTheUnshippedReservation(): void
    {
        $w = $this->world(10);
        [, $a, , $p, $maker, $boss] = $w;
        $t = $this->newTransfer($w, 6);
        $this->toPrepared($t, $boss);
        $line = $t->lines->first();
        try {
            $this->transfers->ship($t, $maker, [$line->id => 7]);
            $this->fail('plus que demandé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->em->clear();
        $t = $this->em->find(\App\Entity\StockTransfer::class, $t->id);
        $maker = $this->em->find(User::class, $maker->id);
        $line = $t->lines->first();
        $this->assertSame('prepared', $t->status, 'échec : rien n’a bougé');
        $this->transfers->ship($t, $maker, [$line->id => 4]);
        $p = $this->em->find(Product::class, $p->id);
        $a = $this->em->find(Warehouse::class, $a->id);
        $this->assertEqualsWithDelta(6.0, $this->stock->getPhysical($p, $a), 0.0005);
        $this->assertEqualsWithDelta(6.0, $this->stock->getAvailable($p, $a), 0.0005, 'les 2 non expédiées sont de nouveau disponibles');
    }

    public function testShipRefusesNothingToShipAndWrongStatus(): void
    {
        $w = $this->world(10);
        [, , , , $maker, $boss] = $w;
        $t = $this->newTransfer($w, 6);
        try {
            $this->transfers->ship($t, $maker);
            $this->fail('pas préparé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->toPrepared($t, $boss);
        $line = $t->lines->first();
        $this->expectException(\DomainException::class);
        $this->transfers->ship($t, $maker, [$line->id => 0]);
    }

    public function testLotTransferThroughWorkflowKeepsLotsAndSupportsPartialReception(): void
    {
        [$c, $a, $b, , $maker, $boss] = $this->world(0);
        $p = $this->product($c, 'LOTX');
        $p->tracking = 'lot';
        $this->em->flush();
        $this->stock->receive($c, $p, $a, $maker, ['quantity' => '5', 'lot_number' => 'L1', 'unit_cost' => '3', 'expiry_date' => '2031-06-30']);
        $this->stock->receive($c, $p, $a, $maker, ['quantity' => '5', 'lot_number' => 'L2', 'unit_cost' => '4']);
        $t = $this->transfers->create($c, $maker, $a, $b, [['product' => $p, 'variant' => null, 'quantity' => 7]], null);
        $this->toPrepared($t, $boss);
        $this->transfers->ship($t, $maker);
        $line = $t->lines->first();
        $this->transfers->receive($t, $maker, [$line->id => 6]);
        $this->transfers->receive($t, $maker, [$line->id => 1]);
        $this->assertSame('received', $t->status);
        $lots = $this->em->getRepository(StockLot::class)->findBy(['product' => $p, 'warehouse' => $b], ['lotNumber' => 'ASC']);
        $this->assertSame(['L1', 'L2'], array_map(fn ($l) => $l->lotNumber, $lots));
        $this->assertEqualsWithDelta([5.0, 2.0], array_map(fn ($l) => (float) $l->quantity, $lots), 0.0005);
        $this->assertSame('2031-06-30', $lots[0]->expiryDate->format('Y-m-d'));
        $this->assertEqualsWithDelta(7.0, $this->stock->getPhysical($p, $b), 0.0005);
        $this->assertEqualsWithDelta(3.0, $this->stock->getPhysical($p, $a), 0.0005);
    }

    // ---------------- Inventaires ----------------

    private function openInventory(array $w, bool $freeze = true, float $threshold = 10.0): \App\Entity\StockInventory
    {
        [$c, $a, , , $maker] = $w;

        return $this->inventories->open($c, $maker, 'Inv test', $a, 'full', null, true, $freeze, $threshold);
    }

    public function testInventoryHappyPathAdjustsStockAndUnfreezes(): void
    {
        $w = $this->world(10);
        [, $a, , $p, $maker, $boss] = $w;
        $inv = $this->openInventory($w);
        $this->assertTrue($this->stock->isFrozen($a));
        $line = $inv->lines->first();
        $this->assertEqualsWithDelta(10.0, (float) $line->theoretical, 0.0005);
        try {
            $this->inventories->finishCount($inv);
            $this->fail('ligne non comptée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->inventories->saveCounts($inv, [$line->id => '9,5']);
        $this->inventories->finishCount($inv);
        $this->assertSame('review', $inv->status, '5 % d’écart < seuil 10 % : pas de recomptage');
        $this->assertSame(1, $this->inventories->validate($inv, $boss));
        $this->assertSame('validated', $inv->status);
        $this->assertFalse($this->stock->isFrozen($a));
        $this->assertEqualsWithDelta(9.5, $this->stock->getPhysical($p, $a), 0.0005);
        $this->assertEqualsWithDelta(-30.0, (float) $inv->gapValue, 0.0005, '-0,5 × coût de valorisation 60 (coût standard)');
        try {
            $this->inventories->validate($inv, $boss);
            $this->fail('double validation');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertEqualsWithDelta(9.5, $this->stock->getPhysical($p, $a), 0.0005, 'pas de double régularisation');
    }

    public function testBigGapForcesRecountAndSecondCountWins(): void
    {
        $w = $this->world(10);
        [, , , $p, , $boss] = $w;
        $inv = $this->openInventory($w);
        $line = $inv->lines->first();
        $this->inventories->saveCounts($inv, [$line->id => '4']);
        $this->inventories->finishCount($inv);
        $this->assertSame('recount', $inv->status);
        $this->assertTrue($line->needsRecount);
        try {
            $this->inventories->finishCount($inv);
            $this->fail('second comptage manquant');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->inventories->saveCounts($inv, [$line->id => '9']);
        $this->inventories->finishCount($inv);
        $this->assertSame('review', $inv->status);
        $this->inventories->validate($inv, $boss);
        $this->assertEqualsWithDelta(9.0, $this->stock->getPhysical($p, $w[1]), 0.0005, 'le recomptage prévaut sur le premier');
    }

    public function testInventoryInputValidationAndStatusGuards(): void
    {
        $w = $this->world(10);
        [$c, $a, , , $maker, $boss] = $w;
        $inv = $this->openInventory($w);
        $line = $inv->lines->first();
        foreach (['abc', '-3'] as $bad) {
            try {
                $this->inventories->saveCounts($inv, [$line->id => $bad]);
                $this->fail("saisie invalide $bad");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->inventories->saveCounts($inv, [$line->id => '']), 'vide = non compté');
        $this->assertSame(0, $this->inventories->saveCounts($inv, [999999 => '3']), 'ligne inconnue ignorée');
        try {
            $this->inventories->validate($inv, $boss);
            $this->fail('validation avant revue');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->openInventory($w);
            $this->fail('un seul inventaire gelant par dépôt');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->inventories->cancel($inv, $maker);
        try {
            $this->inventories->saveCounts($inv, [$line->id => '1']);
            $this->fail('inventaire annulé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        foreach ([['category', null], ['selection', null], ['inconnu', null]] as [$scope]) {
            try {
                $this->inventories->open($c, $maker, 'X', $a, $scope, null, false, false, 10.0);
                $this->fail("périmètre $scope invalide");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([-1.0, 101.0] as $thr) {
            try {
                $this->inventories->open($c, $maker, 'X', $a, 'full', null, false, false, $thr);
                $this->fail('seuil invalide');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInventoryScopeByCategoryAndZeroStockCount(): void
    {
        [$c, $a, , $p, $maker, $boss] = $this->world(10);
        $p->category = 'Luminaires';
        $q = $this->product($c, 'P2');
        $q->category = 'Câbles';
        $this->em->flush();
        $inv = $this->inventories->open($c, $maker, 'Cat', $a, 'category', 'Câbles', false, false, 10.0);
        $this->assertCount(1, $inv->lines);
        $line = $inv->lines->first();
        $this->assertSame($q->id, $line->product->id);
        $this->assertEqualsWithDelta(0.0, (float) $line->theoretical, 0.0005);
        $this->inventories->saveCounts($inv, [$line->id => '0']);
        $this->inventories->finishCount($inv);
        $this->assertSame('review', $inv->status, '0 compté pour 0 théorique : aucun écart');
        $this->assertSame(0, $this->inventories->validate($inv, $boss), 'aucun mouvement sans écart');
    }

    public function testInventoryFoundStockCreatesEntryAtValuationCost(): void
    {
        $w = $this->world(10);
        [, $a, , $p, , $boss] = $w;
        $inv = $this->openInventory($w, false, 50.0);
        $line = $inv->lines->first();
        $this->inventories->saveCounts($inv, [$line->id => '12']);
        $this->inventories->finishCount($inv);
        $this->inventories->validate($inv, $boss);
        $m = $this->em->getRepository(StockMovement::class)->findOneBy(['product' => $p, 'type' => 'adjustment']);
        $this->assertEqualsWithDelta(2.0, (float) $m->quantity, 0.0005);
        $this->assertSame('inventory', $m->sourceType);
        $this->assertEqualsWithDelta(12.0, $this->stock->getPhysical($p, $a), 0.0005);
    }
}
