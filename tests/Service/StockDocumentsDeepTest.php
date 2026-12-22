<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\Product;
use App\Entity\StockLot;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Service\DocumentService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

/** Test approfondi du stock au travers des documents : commande client → livraisons partielles → avoir ; commande fournisseur → réceptions. */
class StockDocumentsDeepTest extends DatabaseTestCase
{
    private DocumentService $docs;
    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = self::getContainer()->get(DocumentService::class);
        $this->stock = self::getContainer()->get(StockService::class);
    }

    private function admin(object $c): User
    {
        $u = new User();
        $u->email = 'adm'.random_int(1, 99999).'@t.io';
        $u->name = 'Adm';
        $u->password = 'x';
        $u->company = $c;
        $u->role = 'admin';
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);

        return $u;
    }

    /** @return array{0: object, 1: object, 2: User, 3: Product, 4: \App\Entity\ThirdParty} */
    private function world(float $stockQty = 10): array
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $u = $this->admin($c);
        $p = $this->product($c, 'DOC1', '100.000');
        $cust = $this->customer($c);
        $this->em->flush();
        if ($stockQty > 0) {
            $this->stock->move($p, $w, $stockQty, 'receipt', 'INIT', null, $u, $c, 60.0);
            $this->em->flush();
        }

        return [$c, $w, $u, $p, $cust];
    }

    private function order(array $w, array $items): CommercialDocument
    {
        [$c, $wh, $u, , $cust] = $w;
        $o = $this->docs->createDocument($c, 'order', $cust, $u, ['warehouse_id' => $wh->id, 'items' => $items]);

        return $o;
    }

    private function deliver(CommercialDocument $order, User $u, array $quantities = []): CommercialDocument
    {
        $d = $this->docs->createFromSource($order, $u, $quantities);
        $this->docs->validateDelivery($d, $u);

        return $d;
    }

    public function testConfirmationReservesAndDeliveryConsumesTheReservation(): void
    {
        $w = $this->world(10);
        [, $wh, $u, $p] = $w;
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 6]]);
        $this->assertSame([], $this->docs->confirmOrder($o, $u));
        $this->assertEqualsWithDelta(6.0, $this->stock->getReserved($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(4.0, $this->stock->getAvailable($p, $wh), 0.0005);
        $this->deliver($o, $u);
        $this->assertSame('delivered', $o->status);
        $this->assertEqualsWithDelta(4.0, $this->stock->getPhysical($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getReserved($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(0.0, (float) $o->lines->first()->reservedQuantity, 0.0005);
    }

    public function testPartialReservationWarnsAndPartialDeliveriesTrackStatus(): void
    {
        $w = $this->world(5);
        [, $wh, $u, $p] = $w;
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 8]]);
        $warnings = $this->docs->confirmOrder($o, $u);
        $this->assertNotEmpty($warnings, 'réservation partielle signalée');
        $this->assertEqualsWithDelta(5.0, (float) $o->lines->first()->reservedQuantity, 0.0005);
        $this->deliver($o, $u, [$o->lines->first()->id => 5]);
        $this->assertSame('partially_delivered', $o->status);
        $this->assertEqualsWithDelta(0.0, $this->stock->getPhysical($p, $wh), 0.0005);
        // réapprovisionnement puis livraison du solde
        $this->stock->move($p, $wh, 10, 'receipt', 'R2', null, $u, $o->company, 60.0);
        $this->em->flush();
        $d2 = $this->deliver($o, $u);
        $this->assertEqualsWithDelta(3.0, (float) $d2->lines->first()->quantity, 0.0005, 'solde = 8 − 5');
        $this->assertSame('delivered', $o->status);
        $this->assertEqualsWithDelta(7.0, $this->stock->getPhysical($p, $wh), 0.0005);
    }

    public function testDeliveryWithInsufficientStockIsRefusedWithoutAnyMovement(): void
    {
        $w = $this->world(2);
        [, $wh, $u, $p] = $w;
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 5]]);
        $this->docs->confirmOrder($o, $u);
        $d = $this->docs->createFromSource($o, $u);
        $before = (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.StockMovement::class.' m')->getSingleScalarResult();
        try {
            $this->docs->validateDelivery($d, $u);
            $this->fail('stock insuffisant');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('insuffisant', $e->getMessage());
        }
        $this->em->flush();
        $this->assertSame($before, (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.StockMovement::class.' m')->getSingleScalarResult());
        $this->assertSame('draft', $d->status);
        $this->assertEqualsWithDelta(2.0, $this->stock->getPhysical($p, $wh), 0.0005);
    }

    /** Deux lignes du même article dans une livraison : le contrôle préalable doit compter la somme, pas chaque ligne isolément. */
    public function testDeliveryWithTwoLinesOfSameProductChecksTheSum(): void
    {
        $w = $this->world(10);
        [, $wh, $u, $p] = $w;
        [$c, , , , $cust] = $w;
        $o = $this->docs->createDocument($c, 'order', $cust, $u, ['items' => [['product_id' => $p->id, 'quantity' => 6], ['product_id' => $p->id, 'quantity' => 6]]]);
        $this->docs->confirmOrder($o, $u); // sans dépôt : aucune réservation
        $d = $this->docs->createFromSource($o, $u);
        $d->warehouse = $wh;
        try {
            $this->docs->validateDelivery($d, $u);
            $this->fail('6 + 6 > 10');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->em->flush(); // un flush ultérieur (journal d'audit, par exemple) ne doit pas enregistrer de sortie partielle
        $this->assertEqualsWithDelta(10.0, $this->stock->getPhysical($p, $wh), 0.0005);
        $this->assertSame('draft', $d->status);
    }

    public function testCancellingAConfirmedOrderReleasesReservationsAndForbidsOnceDelivered(): void
    {
        $w = $this->world(10);
        [, $wh, $u, $p] = $w;
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 4]]);
        $this->docs->confirmOrder($o, $u);
        $this->assertEqualsWithDelta(6.0, $this->stock->getAvailable($p, $wh), 0.0005);
        $this->docs->cancelDocument($o, $u, 'Client parti');
        $this->assertEqualsWithDelta(10.0, $this->stock->getAvailable($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(0.0, $this->stock->getReserved($p, $wh), 0.0005);

        $o2 = $this->order($w, [['product_id' => $p->id, 'quantity' => 3]]);
        $this->docs->confirmOrder($o2, $u);
        $d = $this->deliver($o2, $u);
        foreach ([$d, $o2] as $doc) {
            try {
                $this->docs->cancelDocument($doc, $u, 'Erreur');
                $this->fail('annulation impossible après livraison');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertEqualsWithDelta(7.0, $this->stock->getPhysical($p, $wh), 0.0005);
    }

    public function testDeliveryMovementsCarryTheValuationCostForCumpProducts(): void
    {
        $w = $this->world(0);
        [, $wh, $u, $p] = $w;
        $p->valuationMethod = 'cump';
        $this->stock->move($p, $wh, 10, 'receipt', 'R1', null, $u, $p->company, 40.0);
        $this->em->flush();
        $this->stock->move($p, $wh, 10, 'receipt', 'R2', null, $u, $p->company, 50.0);
        $this->em->flush(); // CUMP = 45, prix d'achat fiche = 60
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 2]]);
        $this->docs->confirmOrder($o, $u);
        $this->deliver($o, $u);
        $m = $this->em->getRepository(StockMovement::class)->findOneBy(['product' => $p, 'type' => 'delivery']);
        $this->assertEqualsWithDelta(45.0, (float) $m->unitCost, 0.0005, 'la sortie est valorisée au CUMP, pas au prix d’achat de la fiche');
    }

    public function testCreditNoteRestocksWithoutDisturbingTheAverageCost(): void
    {
        $w = $this->world(0);
        [$c, $wh, $u, $p, $cust] = $w;
        $p->valuationMethod = 'cump';
        $this->stock->move($p, $wh, 10, 'receipt', 'R1', null, $u, $c, 40.0);
        $this->em->flush();
        $this->stock->move($p, $wh, 10, 'receipt', 'R2', null, $u, $c, 50.0);
        $this->em->flush();
        $this->assertEqualsWithDelta(45.0, (float) $p->avgCost, 0.0005);
        $o = $this->order($w, [['product_id' => $p->id, 'quantity' => 4]]);
        $this->docs->confirmOrder($o, $u);
        $this->deliver($o, $u);
        $credit = new CommercialDocument();
        $credit->company = $c;
        $credit->type = 'credit_note';
        $credit->number = 'AV-1';
        $credit->status = 'draft';
        $credit->thirdParty = $cust;
        $credit->warehouse = $wh;
        $this->em->persist($credit);
        $l = new \App\Entity\DocumentLine();
        $l->document = $credit;
        $l->product = $p;
        $l->designation = 'Retour';
        $l->quantity = '4.000';
        $l->unitPrice = '100.000';
        $credit->lines->add($l);
        $this->em->persist($l);
        $this->em->flush();
        $this->docs->validateCreditNote($credit, $u);
        $this->assertEqualsWithDelta(20.0, $this->stock->getPhysical($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(45.0, (float) $p->avgCost, 0.0005, 'un retour client ne doit pas déplacer le coût moyen vers le prix d’achat de la fiche');
    }

    public function testPurchaseOrderPartialReceiptsUpdateStockCostAndStatus(): void
    {
        [$c, $wh, $u, $p] = $this->world(0);
        $p->valuationMethod = 'cump';
        $sup = $this->customer($c, 'F1');
        $sup->type = 'supplier';
        $this->em->flush();
        $po = $this->docs->createDocument($c, 'purchase_order', $sup, $u, ['warehouse_id' => $wh->id, 'items' => [['product_id' => $p->id, 'quantity' => 10, 'unit_price' => 30]]]);
        $this->docs->confirmPurchaseOrder($po, $u);
        $r1 = $this->docs->createFromSource($po, $u, [$po->lines->first()->id => 4]);
        $this->docs->validateReceipt($r1, $u);
        $this->assertSame('partially_received', $po->status);
        $this->assertEqualsWithDelta(4.0, $this->stock->getPhysical($p, $wh), 0.0005);
        $this->assertEqualsWithDelta(30.0, (float) $p->avgCost, 0.0005);
        $r2 = $this->docs->createFromSource($po, $u);
        $this->assertEqualsWithDelta(6.0, (float) $r2->lines->first()->quantity, 0.0005);
        $this->docs->validateReceipt($r2, $u);
        $this->assertSame('received', $po->status);
        $this->assertEqualsWithDelta(10.0, $this->stock->getPhysical($p, $wh), 0.0005);
        try {
            $this->docs->validateReceipt($r2, $u);
            $this->fail('réception déjà validée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertEqualsWithDelta(10.0, $this->stock->getPhysical($p, $wh), 0.0005, 'pas de double entrée');
    }

    public function testReceiptWithoutWarehouseIsRefused(): void
    {
        [$c, , $u, $p] = $this->world(0);
        $sup = $this->customer($c, 'F2');
        $sup->type = 'supplier';
        $this->em->flush();
        $po = $this->docs->createDocument($c, 'purchase_order', $sup, $u, ['items' => [['product_id' => $p->id, 'quantity' => 3, 'unit_price' => 30]]]);
        $this->docs->confirmPurchaseOrder($po, $u);
        $r = $this->docs->createFromSource($po, $u);
        $r->warehouse = null;
        $this->expectException(\DomainException::class);
        $this->docs->validateReceipt($r, $u);
    }

    public function testLotReceiptThenFefoDeliveryThroughDocuments(): void
    {
        [$c, $wh, $u, , $cust] = $this->world(0);
        $p = $this->product($c, 'LOTD');
        $p->tracking = 'lot';
        $this->em->flush();
        $this->stock->receive($c, $p, $wh, $u, ['quantity' => '5', 'lot_number' => 'LATE', 'expiry_date' => '2035-01-01']);
        $this->stock->receive($c, $p, $wh, $u, ['quantity' => '5', 'lot_number' => 'EARLY', 'expiry_date' => '2032-01-01']);
        $o = $this->docs->createDocument($c, 'order', $cust, $u, ['warehouse_id' => $wh->id, 'items' => [['product_id' => $p->id, 'quantity' => 7]]]);
        $this->docs->confirmOrder($o, $u);
        $this->deliver($o, $u);
        $q = fn (string $n) => (float) $this->em->getRepository(StockLot::class)->findOneBy(['product' => $p, 'lotNumber' => $n])->quantity;
        $this->assertEqualsWithDelta(0.0, $q('EARLY'), 0.0005);
        $this->assertEqualsWithDelta(3.0, $q('LATE'), 0.0005);
        $this->assertEqualsWithDelta(3.0, $this->stock->getPhysical($p, $wh), 0.0005);
    }

    public function testServiceLinesNeverNeedStock(): void
    {
        [$c, $wh, $u, , $cust] = $this->world(0);
        $svc = $this->product($c, 'SVC');
        $svc->type = 'service';
        $this->em->flush();
        $o = $this->docs->createDocument($c, 'order', $cust, $u, ['warehouse_id' => $wh->id, 'items' => [['product_id' => $svc->id, 'quantity' => 3]]]);
        $this->assertSame([], $this->docs->confirmOrder($o, $u));
        $this->deliver($o, $u);
        $this->assertSame(0, (int) $this->em->createQuery('SELECT COUNT(m.id) FROM '.StockMovement::class.' m')->getSingleScalarResult());
    }
}
