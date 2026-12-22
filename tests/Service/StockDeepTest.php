<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\StockLevel;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\StockHoldService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

/** Test approfondi du moteur de stock : mouvements, valorisation, lots/FEFO, réservations, blocages, invariants. */
class StockDeepTest extends DatabaseTestCase
{
    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stock = self::getContainer()->get(StockService::class);
    }

    private function user(object $c, string $email = 'a@t.io', string $role = 'admin'): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = $email;
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = $role;
        $this->em->persist($m);

        return $u;
    }

    /** Mouvement puis flush : les lectures par DQL (totaux, lots) ne voient que les données enregistrées. */
    private function mv(Product $p, Warehouse $w, float $q, string $type, ?float $cost = null, ?ProductVariant $v = null, ?string $lot = null, ?\DateTimeImmutable $exp = null, float $rel = 0.0): void
    {
        $this->stock->move($p, $w, $q, $type, 'T', null, null, $p->company, $cost, null, null, $rel, $v, $lot, $exp);
        $this->em->flush();
    }

    private function tracked(object $c, string $sku, string $mode = 'lot'): Product
    {
        $p = $this->product($c, $sku);
        $p->tracking = $mode;

        return $p;
    }

    /** Invariant : stock du niveau = somme des mouvements ; pour un article suivi, = somme des lots. */
    private function assertConsistent(Product $p, Warehouse $w, ?ProductVariant $v = null): void
    {
        $this->em->flush();
        $level = $this->stock->getLevel($p, $w, false, $v);
        $moves = (float) $this->em->createQuery('SELECT COALESCE(SUM(m.quantity),0) FROM '.StockMovement::class.' m WHERE m.product = :p AND m.warehouse = :w AND '.($v ? 'm.variant = :v' : 'm.variant IS NULL'))
            ->setParameters(array_filter(['p' => $p, 'w' => $w, 'v' => $v]))->getSingleScalarResult();
        $this->assertEqualsWithDelta($moves, $level ? $level->getQuantityFloat() : 0.0, 0.0005, 'niveau = somme des mouvements');
        if ($p->usesLots()) {
            $lots = (float) $this->em->createQuery('SELECT COALESCE(SUM(l.quantity),0) FROM '.StockLot::class.' l WHERE l.product = :p AND l.warehouse = :w')->setParameters(['p' => $p, 'w' => $w])->getSingleScalarResult();
            $this->assertEqualsWithDelta($lots, $level ? $level->getQuantityFloat() : 0.0, 0.0005, 'niveau = somme des lots');
        }
        $this->assertGreaterThanOrEqual(-0.0005, $level ? $level->getAvailable() + ($this->allowsNeg($p) ? 1e9 : 0) : 0.0, 'disponible jamais négatif');
    }

    private function allowsNeg(Product $p): bool
    {
        return (bool) $p->company?->allowNegativeStock;
    }

    public function testCumpWeightedAverageAndExitDoesNotChangeIt(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->valuationMethod = 'cump';
        $u = $this->user($c);
        $this->em->flush();
        $this->mv($p, $w, 10, 'receipt', 10.0);
        $this->assertEqualsWithDelta(10.0, (float) $p->avgCost, 0.0005);
        $this->mv($p, $w, 30, 'receipt', 20.0);
        $this->assertEqualsWithDelta(17.5, (float) $p->avgCost, 0.0005, '(10*10+30*20)/40');
        $this->mv($p, $w, -15, 'delivery');
        $this->assertEqualsWithDelta(17.5, (float) $p->avgCost, 0.0005, 'une sortie ne change pas le CUMP');
        $this->mv($p, $w, 5, 'receipt', 30.0);
        $this->assertEqualsWithDelta((25 * 17.5 + 5 * 30) / 30, (float) $p->avgCost, 0.001);
        $this->assertConsistent($p, $w);
    }

    public function testCumpResetsWhenStockWasEmpty(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->valuationMethod = 'cump';
        $u = $this->user($c);
        $this->em->flush();
        $this->mv($p, $w, 4, 'receipt', 10.0);
        $this->mv($p, $w, -4, 'delivery');
        $this->mv($p, $w, 2, 'receipt', 50.0);
        $this->assertEqualsWithDelta(50.0, (float) $p->avgCost, 0.0005, 'stock vide : le nouveau coût remplace l’ancien');
    }

    public function testTransferInDoesNotChangeAverageCost(): void
    {
        $c = $this->company();
        $a = $this->warehouse($c, 'A');
        $b = $this->warehouse($c, 'B');
        $p = $this->product($c);
        $p->valuationMethod = 'cump';
        $u = $this->user($c);
        $this->em->flush();
        $this->mv($p, $a, 10, 'receipt', 10.0);
        $this->mv($p, $a, 10, 'receipt', 20.0); // cump 15
        $this->stock->transfer($p, $a, $b, 8, null, $u);
        $this->assertEqualsWithDelta(15.0, (float) $p->avgCost, 0.0005);
        $this->assertEqualsWithDelta(12.0, $this->stock->getPhysical($p, $a), 0.0005);
        $this->assertEqualsWithDelta(8.0, $this->stock->getPhysical($p, $b), 0.0005);
        $this->assertEqualsWithDelta(20.0, $this->stock->getTotalPhysical($p), 0.0005, 'un transfert conserve le total');
        $this->assertConsistent($p, $a);
        $this->assertConsistent($p, $b);
    }

    public function testExactAvailableCanBeShippedButNotMore(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 5, 'receipt', 'R', null, $u, $c);
        $this->stock->move($p, $w, -5, 'delivery', 'D', null, $u, $c);
        $this->assertEqualsWithDelta(0.0, $this->stock->getPhysical($p, $w), 0.0005);
        $this->expectException(\DomainException::class);
        $this->stock->move($p, $w, -0.001, 'delivery', 'D2', null, $u, $c);
    }

    public function testFailedExitLeavesNoPartialStateAndTinyQuantitiesAreIgnored(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 3, 'receipt', 'R', null, $u, $c);
        $this->em->flush();
        $before = (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.StockMovement::class.' m')->getSingleScalarResult();
        $this->assertNull($this->stock->move($p, $w, 0.0001, 'receipt', 'X', null, $u, $c), 'quantité négligeable ignorée');
        try {
            $this->stock->move($p, $w, -4, 'delivery', 'D', null, $u, $c);
            $this->fail('stock insuffisant attendu');
        } catch (\DomainException) {
        }
        $this->em->flush();
        $this->assertSame($before, (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.StockMovement::class.' m')->getSingleScalarResult());
        $this->assertEqualsWithDelta(3.0, $this->stock->getPhysical($p, $w), 0.0005);
    }

    public function testLotsAreConsumedFefoThenFifo(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->tracked($c, 'LOT1');
        $u = $this->user($c);
        $this->em->flush();
        $d = new \DateTimeImmutable('today');
        $this->stock->move($p, $w, 5, 'receipt', 'R1', null, $u, $c, 10.0, null, null, 0.0, null, 'L-LATE', $d->modify('+90 days'));
        $this->stock->move($p, $w, 5, 'receipt', 'R2', null, $u, $c, 11.0, null, null, 0.0, null, 'L-SOON', $d->modify('+10 days'));
        $this->stock->move($p, $w, 5, 'receipt', 'R3', null, $u, $c, 12.0, null, null, 0.0, null, 'L-NONE', null);
        $this->em->flush();
        $this->stock->move($p, $w, -7, 'delivery', 'D', null, $u, $c);
        $this->em->flush();
        $q = fn (string $n) => (float) $this->em->getRepository(StockLot::class)->findOneBy(['product' => $p, 'lotNumber' => $n])->quantity;
        $this->assertEqualsWithDelta(0.0, $q('L-SOON'), 0.0005, 'péremption la plus proche d’abord');
        $this->assertEqualsWithDelta(3.0, $q('L-LATE'), 0.0005);
        $this->assertEqualsWithDelta(5.0, $q('L-NONE'), 0.0005, 'sans date : en dernier');
        // une sortie multi-lots produit un mouvement par lot, au coût du lot
        $outs = $this->em->getRepository(StockMovement::class)->findBy(['product' => $p, 'type' => 'delivery']);
        $this->assertCount(2, $outs);
        $costs = array_map(fn ($m) => (float) $m->unitCost, $outs);
        sort($costs);
        $this->assertEqualsWithDelta([10.0, 11.0], $costs, 0.0005);
        $this->assertConsistent($p, $w);
    }

    public function testLotReceiptRequiresNumberAndSameLotAccumulates(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->tracked($c, 'LOT2');
        $u = $this->user($c);
        $this->em->flush();
        try {
            $this->stock->receive($c, $p, $w, $u, ['quantity' => '3']);
            $this->fail('numéro de lot obligatoire');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('lot', $e->getMessage());
        }
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '3', 'lot_number' => 'A1', 'unit_cost' => '10']);
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '2', 'lot_number' => 'A1', 'unit_cost' => '20', 'expiry_date' => '2030-01-31']);
        $lots = $this->em->getRepository(StockLot::class)->findBy(['product' => $p]);
        $this->assertCount(1, $lots, 'même numéro = même lot');
        $this->assertEqualsWithDelta(5.0, (float) $lots[0]->quantity, 0.0005);
        $this->assertEqualsWithDelta(14.0, (float) $lots[0]->unitCost, 0.0005, 'coût du lot pondéré');
        $this->assertSame('2030-01-31', $lots[0]->expiryDate->format('Y-m-d'));
        $this->assertConsistent($p, $w);
    }

    public function testReceiveValidations(): void
    {
        $c = $this->company();
        $other = $this->company();
        $w = $this->warehouse($c);
        $wo = $this->warehouse($other, 'X');
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        foreach ([
            ['quantity' => '0'], ['quantity' => '-2'], ['quantity' => 'abc'],
            ['quantity' => '1', 'unit_cost' => '-5'], ['quantity' => '1', 'expiry_date' => '31/12/2030'],
        ] as $bad) {
            try {
                $this->stock->receive($c, $p, $w, $u, $bad);
                $this->fail('refus attendu pour '.json_encode($bad));
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $this->stock->receive($c, $p, $wo, $u, ['quantity' => '1']);
            $this->fail('dépôt d’une autre société');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '1,5', 'unit_cost' => '2,5']);
        $this->assertEqualsWithDelta(1.5, $this->stock->getPhysical($p, $w), 0.0005, 'virgule décimale acceptée');
    }

    public function testReservationsNeverExceedAvailableAndReleaseOnShipment(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 10, 'receipt', 'R', null, $u, $c);
        $this->assertEqualsWithDelta(6.0, $this->stock->reserve($p, $w, 6, null), 0.0005);
        $this->assertEqualsWithDelta(4.0, $this->stock->reserve($p, $w, 9, null), 0.0005, 'réservation plafonnée au disponible');
        $this->assertEqualsWithDelta(0.0, $this->stock->reserve($p, $w, 1, null), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getAvailable($p, $w), 0.0005);
        // expédier la partie réservée libère la réservation et ne demande pas de disponible en plus
        $this->stock->move($p, $w, -6, 'delivery', 'D', null, $u, $c, null, null, null, 6.0);
        $this->assertEqualsWithDelta(4.0, $this->stock->getPhysical($p, $w), 0.0005);
        $this->assertEqualsWithDelta(4.0, $this->stock->getReserved($p, $w), 0.0005);
        $this->stock->releaseReservation($p, $w, 100, null);
        $this->assertEqualsWithDelta(0.0, $this->stock->getReserved($p, $w), 0.0005, 'jamais de réservé négatif');
        $this->assertEqualsWithDelta(0.0, $this->stock->reserve($p, $w, -3, null), 0.0005);
        $this->assertConsistent($p, $w);
    }

    public function testReservedStockCannotBeSoldToSomeoneElse(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 10, 'receipt', 'R', null, $u, $c);
        $this->stock->reserve($p, $w, 8, null);
        $this->expectException(\DomainException::class);
        $this->stock->move($p, $w, -3, 'delivery', 'D', null, $u, $c);
    }

    public function testNegativeStockAllowedOnlyWithoutLotTracking(): void
    {
        $c = $this->company();
        $c->allowNegativeStock = true;
        $w = $this->warehouse($c);
        $plain = $this->product($c, 'N1');
        $lot = $this->tracked($c, 'N2');
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($plain, $w, -2, 'delivery', 'D', null, $u, $c);
        $this->assertEqualsWithDelta(-2.0, $this->stock->getPhysical($plain, $w), 0.0005);
        $this->expectException(\DomainException::class);
        $this->stock->move($lot, $w, -1, 'delivery', 'D', null, $u, $c);
    }

    public function testServicesAndNonStockablesNeverMove(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->type = 'service';
        $u = $this->user($c);
        $this->em->flush();
        $this->assertNull($this->stock->move($p, $w, 5, 'receipt', 'R', null, $u, $c));
        $this->assertNull($this->stock->move($p, $w, -5, 'delivery', 'D', null, $u, $c));
        $this->assertSame(0, (int) $this->em->createQuery('SELECT COUNT(l.id) FROM '.StockLevel::class.' l')->getSingleScalarResult());
        $this->expectException(\DomainException::class);
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '1']);
    }

    public function testVariantsAreIsolatedFromEachOtherAndFromTheParent(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->hasVariants = true;
        $u = $this->user($c);
        $v1 = new ProductVariant();
        $v1->company = $c;
        $v1->product = $p;
        $v1->sku = 'P1-S';
        $v2 = new ProductVariant();
        $v2->company = $c;
        $v2->product = $p;
        $v2->sku = 'P1-M';
        $this->em->persist($v1);
        $this->em->persist($v2);
        $this->em->flush();
        $this->mv($p, $w, 5, 'receipt', null, $v1);
        $this->mv($p, $w, 3, 'receipt', null, $v2);
        $this->assertEqualsWithDelta(5.0, $this->stock->getPhysical($p, $w, $v1), 0.0005);
        $this->assertEqualsWithDelta(3.0, $this->stock->getPhysical($p, $w, $v2), 0.0005);
        $this->assertEqualsWithDelta(8.0, $this->stock->getTotalPhysical($p), 0.0005);
        $this->assertEqualsWithDelta(5.0, $this->stock->getTotalPhysical($p, $v1), 0.0005);
        try {
            $this->stock->move($p, $w, -6, 'delivery', 'D', null, $u, $c, null, null, null, 0.0, $v1);
            $this->fail('la variante S n’a que 5');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertConsistent($p, $w, $v1);
        $this->assertConsistent($p, $w, $v2);
    }

    public function testInventoryAdjustmentSetsPhysicalAndIsIdempotent(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 10, 'receipt', 'R', null, $u, $c);
        $m = $this->stock->adjustInventory($p, $w, 7, 'Casse', $u);
        $this->assertEqualsWithDelta(-3.0, (float) $m->quantity, 0.0005);
        $this->assertNull($this->stock->adjustInventory($p, $w, 7, 'Casse', $u), 'même comptage : aucun mouvement');
        $up = $this->stock->adjustInventory($p, $w, 12.5, 'Trouvé', $u);
        $this->assertEqualsWithDelta(5.5, (float) $up->quantity, 0.0005);
        $this->assertEqualsWithDelta(12.5, $this->stock->getPhysical($p, $w), 0.0005);
        $this->assertConsistent($p, $w);
    }

    public function testInventoryAdjustmentOnLotProductKeepsLotsConsistent(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->tracked($c, 'LOT3');
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '10', 'lot_number' => 'L1']);
        $this->stock->adjustInventory($p, $w, 6, 'Perte', $u);
        $this->assertConsistent($p, $w);
        $this->stock->adjustInventory($p, $w, 9, 'Trouvé', $u);
        $this->assertConsistent($p, $w);
        $this->assertEqualsWithDelta(9.0, $this->stock->getPhysical($p, $w), 0.0005);
    }

    public function testHoldBlocksLotAndOnlyFreeLotIsConsumed(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->tracked($c, 'LOT4');
        $u = $this->user($c);
        $this->em->flush();
        $d = new \DateTimeImmutable('today');
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '5', 'lot_number' => 'SOON', 'expiry_date' => $d->modify('+5 days')->format('Y-m-d')]);
        $this->stock->receive($c, $p, $w, $u, ['quantity' => '5', 'lot_number' => 'LATER', 'expiry_date' => $d->modify('+60 days')->format('Y-m-d')]);
        $soon = $this->em->getRepository(StockLot::class)->findOneBy(['lotNumber' => 'SOON']);
        $holds = self::getContainer()->get(StockHoldService::class);
        $h = $holds->place($p, null, $w, $soon, 5, 'quarantine', 'Contrôle', $u);
        $this->assertEqualsWithDelta(5.0, $this->stock->getAvailable($p, $w), 0.0005);
        $this->stock->move($p, $w, -5, 'delivery', 'D', null, $u, $c);
        $this->em->flush();
        $this->assertEqualsWithDelta(5.0, (float) $soon->quantity, 0.0005, 'lot bloqué intact');
        try {
            $this->stock->move($p, $w, -1, 'delivery', 'D2', null, $u, $c);
            $this->fail('plus rien de libre');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $holds->release($h, $u, null);
        $this->stock->move($p, $w, -2, 'delivery', 'D3', null, $u, $c);
        $this->assertConsistent($p, $w);
    }

    public function testHoldValidationAndDoubleResolution(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 5, 'receipt', 'R', null, $u, $c);
        $holds = self::getContainer()->get(StockHoldService::class);
        foreach ([[6, 'blocked', 'x'], [0, 'blocked', 'x'], [2, 'blocked', ' '], [2, 'inconnu', 'x']] as [$q, $k, $r]) {
            try {
                $holds->place($p, null, $w, null, $q, $k, $r, $u);
                $this->fail("refus attendu $q/$k/$r");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $h = $holds->place($p, null, $w, null, 2, 'blocked', 'Casse', $u);
        $holds->release($h, $u, null);
        try {
            $holds->scrap($h, $u, null);
            $this->fail('un blocage libéré ne peut plus être mis au rebut');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertEqualsWithDelta(5.0, $this->stock->getPhysical($p, $w), 0.0005);
        $this->assertEqualsWithDelta(0.0, (float) $this->stock->getLevel($p, $w)->blocked, 0.0005);
    }

    public function testSerialNumbersCannotBeSoldTwiceNorReceivedWithWrongCount(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->tracked($c, 'SN1', 'serial');
        $u = $this->user($c);
        $this->em->flush();
        try {
            $this->stock->move($p, $w, 3, 'receipt', 'R', null, $u, $c, 5.0, null, null, 0.0, null, "S1\nS2");
            $this->fail('3 unités mais 2 numéros');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->mv($p, $w, 2, 'receipt', 5.0, null, "S1\nS2");
        $this->assertEqualsWithDelta(2.0, $this->stock->getPhysical($p, $w), 0.0005);
        $this->mv($p, $w, -2, 'delivery');
        $this->assertEqualsWithDelta(0.0, $this->stock->getPhysical($p, $w), 0.0005);
        try {
            $this->stock->move($p, $w, -1, 'delivery', 'D2', null, $u, $c);
            $this->fail('série déjà sortie');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testFrozenWarehouseBlocksMovementsExceptInventoryAdjustments(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 5, 'receipt', 'R', null, $u, $c);
        $inv = self::getContainer()->get(\App\Service\StockInventoryService::class);
        $i = $inv->open($c, $u, 'Inv', $w, 'full', null, false, true, 10.0);
        $this->assertTrue($this->stock->isFrozen($w));
        foreach ([[1, 'receipt'], [-1, 'delivery']] as [$q, $t]) {
            try {
                $this->stock->move($p, $w, $q, $t, 'X', null, $u, $c);
                $this->fail('dépôt gelé');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('gelé', $e->getMessage());
            }
        }
        $inv->cancel($i, $u);
        $this->assertFalse($this->stock->isFrozen($w), 'annuler l’inventaire dégèle');
        $this->stock->move($p, $w, 1, 'receipt', 'R2', null, $u, $c);
        $this->assertEqualsWithDelta(6.0, $this->stock->getPhysical($p, $w), 0.0005);
    }

    public function testTransferValidations(): void
    {
        $c = $this->company();
        $a = $this->warehouse($c, 'A');
        $b = $this->warehouse($c, 'B');
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $a, 5, 'receipt', 'R', null, $u, $c);
        foreach ([[$a, $a, 1], [$a, $b, 0], [$a, $b, -2], [$a, $b, 6]] as [$f, $t, $q]) {
            try {
                $this->stock->transfer($p, $f, $t, $q, null, $u);
                $this->fail('refus attendu');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->em->clear();
        $this->assertEqualsWithDelta(5.0, (float) $this->em->getRepository(StockLevel::class)->findOneBy([])->quantity, 0.0005, 'aucun effet après refus');
    }

    public function testLotTransferKeepsLotNumbersExpiryAndCostAtDestination(): void
    {
        $c = $this->company();
        $a = $this->warehouse($c, 'A');
        $b = $this->warehouse($c, 'B');
        $p = $this->tracked($c, 'LOT5');
        $u = $this->user($c);
        $this->em->flush();
        $exp = new \DateTimeImmutable('today +20 days');
        $this->stock->receive($c, $p, $a, $u, ['quantity' => '4', 'lot_number' => 'L1', 'unit_cost' => '10', 'expiry_date' => $exp->format('Y-m-d')]);
        $this->stock->receive($c, $p, $a, $u, ['quantity' => '4', 'lot_number' => 'L2', 'unit_cost' => '12']);
        $this->stock->transfer($p, $a, $b, 6, null, $u);
        $dest = $this->em->getRepository(StockLot::class)->findBy(['product' => $p, 'warehouse' => $b], ['lotNumber' => 'ASC']);
        $this->assertSame(['L1', 'L2'], array_map(fn ($l) => $l->lotNumber, $dest));
        $this->assertEqualsWithDelta([4.0, 2.0], array_map(fn ($l) => (float) $l->quantity, $dest), 0.0005);
        $this->assertSame($exp->format('Y-m-d'), $dest[0]->expiryDate->format('Y-m-d'));
        $this->assertEqualsWithDelta(10.0, (float) $dest[0]->unitCost, 0.0005);
        $this->assertConsistent($p, $a);
        $this->assertConsistent($p, $b);
    }

    /** Régression : le plan de lots d'un transfert doit ignorer les lots bloqués, comme le fait la sortie réelle. */
    public function testLotTransferSkipsHeldLotConsistently(): void
    {
        $c = $this->company();
        $a = $this->warehouse($c, 'A');
        $b = $this->warehouse($c, 'B');
        $p = $this->tracked($c, 'LOT6');
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->receive($c, $p, $a, $u, ['quantity' => '5', 'lot_number' => 'HELD', 'expiry_date' => (new \DateTimeImmutable('today +5 days'))->format('Y-m-d')]);
        $this->stock->receive($c, $p, $a, $u, ['quantity' => '5', 'lot_number' => 'FREE', 'expiry_date' => (new \DateTimeImmutable('today +50 days'))->format('Y-m-d')]);
        $held = $this->em->getRepository(StockLot::class)->findOneBy(['lotNumber' => 'HELD']);
        self::getContainer()->get(StockHoldService::class)->place($p, null, $a, $held, 5, 'quarantine', 'QC', $u);
        $this->stock->transfer($p, $a, $b, 3, null, $u);
        $this->em->flush();
        $this->assertEqualsWithDelta(5.0, (float) $held->quantity, 0.0005, 'lot bloqué non touché à la source');
        $dest = $this->em->getRepository(StockLot::class)->findBy(['product' => $p, 'warehouse' => $b]);
        $this->assertCount(1, $dest);
        $this->assertSame('FREE', $dest[0]->lotNumber, 'le lot recréé à destination est celui réellement sorti');
        $this->assertConsistent($p, $a);
        $this->assertConsistent($p, $b);
    }

    /** Régression : deux entrées du même article dans une même unité de travail (deux lignes d'une réception) — le CUMP doit les cumuler. */
    public function testCumpIsCorrectWhenTwoReceiptsHappenBeforeAnyFlush(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->valuationMethod = 'cump';
        $u = $this->user($c);
        $this->em->flush();
        $this->stock->move($p, $w, 10, 'receipt', 'R', null, $u, $c, 10.0);
        $this->stock->move($p, $w, 10, 'receipt', 'R', null, $u, $c, 20.0);
        $this->em->flush();
        $this->assertEqualsWithDelta(15.0, (float) $p->avgCost, 0.0005);
    }

    /** Régression : constater une perte à l'inventaire doit marcher même si le stock est réservé par des commandes. */
    public function testInventoryLossIsAppliedEvenWhenStockIsReserved(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $this->mv($p, $w, 8, 'receipt', 10.0);
        $this->stock->reserve($p, $w, 4, null);
        $this->em->flush();
        $m = $this->stock->adjustInventory($p, $w, 3, 'Perte constatée', $u);
        $this->assertEqualsWithDelta(-5.0, (float) $m->quantity, 0.0005);
        $this->assertEqualsWithDelta(3.0, $this->stock->getPhysical($p, $w), 0.0005);
        $this->assertEqualsWithDelta(4.0, $this->stock->getReserved($p, $w), 0.0005, 'la réservation reste, désormais supérieure au stock');
        try {
            $this->stock->adjustInventory($p, $w, -1, 'Impossible', $u);
        } catch (\Throwable) {
        }
        $this->em->flush();
        $this->assertGreaterThanOrEqual(0.0, $this->stock->getPhysical($p, $w), 'le stock physique ne devient jamais négatif');
    }
}
