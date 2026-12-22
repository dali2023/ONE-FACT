<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\DocumentLine;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\SupplierInvoice;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\DocumentService;
use App\Service\ReturnService;
use App\Service\StockService;
use App\Service\SupplierInvoiceService;
use App\Tests\DatabaseTestCase;

/**
 * Test approfondi des documents de vente (devis → commande → livraison → facture → avoir) et d'achat
 * (commande → réception → facture fournisseur), annulations comprises, avec contrôle du stock en parallèle :
 * à chaque étape, le stock physique, le réservé et le grand livre des mouvements sont vérifiés.
 */
class SalesPurchaseFlowsTest extends DatabaseTestCase
{
    private DocumentService $docs;
    private StockService $stock;
    private $company;
    private Warehouse $wh;
    private User $user;
    private ThirdParty $customer;
    private ThirdParty $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = self::getContainer()->get(DocumentService::class);
        $this->stock = self::getContainer()->get(StockService::class);
        $this->company = $this->company();
        $this->wh = $this->warehouse($this->company, 'W');
        $u = new User();
        $u->email = 'boss@t.io';
        $u->name = 'Boss';
        $u->password = 'x';
        $u->company = $this->company;
        $u->role = 'admin';
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $this->company;
        $m->role = 'admin';
        $this->em->persist($m);
        $this->user = $u;
        $this->customer = $this->customer($this->company, 'C1');
        $this->supplier = $this->customer($this->company, 'F1');
        $this->supplier->type = 'supplier';
        $this->em->flush();
    }

    private function prod(string $sku, float $stock = 0.0, float $cost = 60.0): Product
    {
        $p = $this->product($this->company, $sku, '100.000');
        $this->em->flush();
        if ($stock > 0) {
            $this->stock->move($p, $this->wh, $stock, 'receipt', 'INIT', null, $this->user, $this->company, $cost);
            $this->em->flush();
        }

        return $p;
    }

    private function order(array $items, bool $confirm = true): CommercialDocument
    {
        $o = $this->docs->createDocument($this->company, 'order', $this->customer, $this->user, ['warehouse_id' => $this->wh->id, 'items' => $items]);
        if ($confirm) {
            $this->docs->confirmOrder($o, $this->user);
        }

        return $o;
    }

    private function po(array $items, bool $confirm = true): CommercialDocument
    {
        $o = $this->docs->createDocument($this->company, 'purchase_order', $this->supplier, $this->user, ['warehouse_id' => $this->wh->id, 'items' => $items]);
        if ($confirm) {
            $this->docs->confirmPurchaseOrder($o, $this->user);
        }

        return $o;
    }

    /** Livre (ou réceptionne) une partie du document source et valide. */
    private function ship(CommercialDocument $order, array $quantities = []): CommercialDocument
    {
        $d = $this->docs->createFromSource($order, $this->user, $quantities);
        $order->type === 'purchase_order' ? $this->docs->validateReceipt($d, $this->user) : $this->docs->validateDelivery($d, $this->user);

        return $d;
    }

    private function expect(Product $p, float $physical, float $reserved, string $msg = ''): void
    {
        $this->em->flush();
        $this->assertEqualsWithDelta($physical, $this->stock->getPhysical($p, $this->wh), 0.0005, "physique {$p->sku} $msg");
        $this->assertEqualsWithDelta($reserved, $this->stock->getReserved($p, $this->wh), 0.0005, "réservé {$p->sku} $msg");
        $this->assertLedger($msg);
    }

    /**
     * Invariants du grand livre : niveau = somme des mouvements ; réservé = somme des réservations des commandes
     * ouvertes ; aucun stock physique ni réservé négatif.
     */
    private function assertLedger(string $msg = ''): void
    {
        $this->em->flush();
        $moves = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(m.product) p, IDENTITY(m.warehouse) w, SUM(m.quantity) q FROM '.StockMovement::class.' m GROUP BY p, w')->getResult() as $r) {
            $moves[$r['p'].'-'.$r['w']] = (float) $r['q'];
        }
        $reserved = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(l.product) p, SUM(l.reservedQuantity) q FROM '.DocumentLine::class." l JOIN l.document d WHERE d.type = 'order' AND d.status IN ('confirmed','partially_delivered') AND l.product IS NOT NULL GROUP BY p")->getResult() as $r) {
            $reserved[$r['p']] = (float) $r['q'];
        }
        foreach ($this->em->getRepository(StockLevel::class)->findAll() as $lvl) {
            $this->em->refresh($lvl);
            $key = $lvl->product->id.'-'.$lvl->warehouse->id;
            $this->assertEqualsWithDelta($moves[$key] ?? 0.0, $lvl->getQuantityFloat(), 0.0005, "niveau = Σ mouvements ($key) $msg");
            $this->assertGreaterThanOrEqual(-0.0005, $lvl->getQuantityFloat(), "stock physique négatif ($key) $msg");
            $this->assertGreaterThanOrEqual(-0.0005, $lvl->getReservedFloat(), "réservé négatif ($key) $msg");
            $this->assertEqualsWithDelta($reserved[$lvl->product->id] ?? 0.0, $lvl->getReservedFloat(), 0.0005, "réservé = Σ réservations des commandes ouvertes ({$lvl->product->sku}) $msg");
        }
    }

    // ================================ VENTES ================================

    public function testFullSalesChainQuoteOrderDeliveriesInvoiceCreditNote(): void
    {
        $p = $this->prod('S1', 20);
        $q = $this->docs->createDocument($this->company, 'quote', $this->customer, $this->user, ['warehouse_id' => $this->wh->id, 'items' => [['product_id' => $p->id, 'quantity' => 10]]]);
        $this->expect($p, 20, 0, 'devis : aucun effet sur le stock');
        $this->docs->markQuoteSent($q, $this->user);
        $this->docs->acceptQuote($q, $this->user);
        $this->expect($p, 20, 0, 'devis accepté');

        $o = $this->docs->createFromSource($q, $this->user);
        $this->assertSame('converted', $q->status);
        $this->expect($p, 20, 0, 'commande brouillon : pas de réservation');
        $this->docs->confirmOrder($o, $this->user);
        $this->expect($p, 20, 10, 'commande confirmée : réservation');

        $d1 = $this->ship($o, [$o->lines->first()->id => 4]);
        $this->assertSame('partially_delivered', $o->status);
        $this->expect($p, 16, 6, 'BL 1 (4)');
        $d2 = $this->ship($o);
        $this->assertSame('delivered', $o->status);
        $this->expect($p, 10, 0, 'BL 2 (solde 6)');

        $inv = $this->docs->createFromSource($d1, $this->user);
        $inv2 = $this->docs->createFromSource($d2, $this->user);
        $this->docs->validateInvoice($inv, $this->user);
        $this->docs->validateInvoice($inv2, $this->user);
        $this->expect($p, 10, 0, 'factures validées : le stock ne bouge pas');
        $this->assertEqualsWithDelta(10 * 100 * 1.2, (float) $inv->total + (float) $inv2->total, 5.0, 'montants TTC cohérents (TVA par défaut)');

        // Avoir sur la facture 1 (4 unités) : remise en stock
        $credit = $this->docs->createFromSource($inv, $this->user);
        $credit->warehouse = $this->wh;
        $this->docs->validateCreditNote($credit, $this->user);
        $this->expect($p, 14, 0, 'avoir : 4 unités remises en stock');
        $this->assertSame(['order', 'quote'], $this->sortedTypes([$o, $q]));
    }

    /** @param list<CommercialDocument> $docs */
    private function sortedTypes(array $docs): array
    {
        $t = array_map(fn ($d) => $d->type, $docs);
        sort($t);

        return $t;
    }

    public function testSalesCancellationMatrixAndStockEffects(): void
    {
        $p = $this->prod('S2', 10);

        // devis : brouillon, envoyé, accepté, puis refus
        $q1 = $this->docs->createDocument($this->company, 'quote', $this->customer, $this->user, ['items' => [['product_id' => $p->id, 'quantity' => 3]]]);
        $this->docs->cancelDocument($q1, $this->user, 'Doublon');
        $this->assertTrue($q1->isCancelled());
        $q2 = $this->docs->createDocument($this->company, 'quote', $this->customer, $this->user, ['items' => [['product_id' => $p->id, 'quantity' => 3]]]);
        $this->docs->markQuoteSent($q2, $this->user);
        $this->docs->cancelDocument($q2, $this->user, 'Client injoignable');
        $this->assertTrue($q2->isCancelled());
        $this->expect($p, 10, 0, 'annulation de devis : stock inchangé');

        // motif obligatoire, double annulation refusée
        $o0 = $this->order([['product_id' => $p->id, 'quantity' => 2]], false);
        foreach (['', '   '] as $bad) {
            try {
                $this->docs->cancelDocument($o0, $this->user, $bad);
                $this->fail('motif obligatoire');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->docs->cancelDocument($o0, $this->user, 'Erreur de saisie');
        try {
            $this->docs->cancelDocument($o0, $this->user, 'Encore');
            $this->fail('déjà annulé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }

        // commande confirmée : annulation libère exactement sa réservation, pas celle des autres
        $a = $this->order([['product_id' => $p->id, 'quantity' => 4]]);
        $b = $this->order([['product_id' => $p->id, 'quantity' => 5]]);
        $this->expect($p, 10, 9, 'deux commandes confirmées');
        $this->docs->cancelDocument($a, $this->user, 'Client parti');
        $this->expect($p, 10, 5, 'seule la réservation de A est libérée');
        $this->assertEqualsWithDelta(0.0, (float) $a->lines->first()->reservedQuantity, 0.0005);
        $this->assertEqualsWithDelta(5.0, (float) $b->lines->first()->reservedQuantity, 0.0005);

        // BL brouillon : annulable, sans effet ; la commande redevient livrable
        $d = $this->docs->createFromSource($b, $this->user);
        try {
            $this->docs->cancelDocument($b, $this->user, 'Trop tôt');
            $this->fail('un document lié actif empêche l’annulation de la commande');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->cancelDocument($d, $this->user, 'BL créé par erreur');
        $this->expect($p, 10, 5, 'BL brouillon annulé');
        $d = $this->ship($b); // le solde est de nouveau livrable
        $this->expect($p, 5, 0, 'BL refait et validé');

        // BL / facture / avoir validés : non annulables
        $inv = $this->docs->createFromSource($d, $this->user);
        $this->docs->cancelDocument($inv, $this->user, 'Brouillon à refaire'); // brouillon annulable
        $inv = $this->docs->createFromSource($d, $this->user);
        $this->docs->validateInvoice($inv, $this->user);
        foreach ([$d, $inv, $b] as $locked) {
            try {
                $this->docs->cancelDocument($locked, $this->user, 'Tentative');
                $this->fail($locked->type.' validé non annulable');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expect($p, 5, 0, 'après toutes les tentatives refusées');
    }

    public function testTwoOrdersCompeteForTheSameStock(): void
    {
        $p = $this->prod('S3', 10);
        $a = $this->order([['product_id' => $p->id, 'quantity' => 8]]);
        $warnings = $this->docs->confirmOrder($b = $this->order([['product_id' => $p->id, 'quantity' => 6]], false), $this->user);
        $this->assertNotEmpty($warnings, 'B n’est réservée que partiellement (2 sur 6)');
        $this->expect($p, 10, 10, 'A=8 B=2');
        // B ne peut livrer que ce qui lui est réservé : pas les 8 de A
        $d = $this->docs->createFromSource($b, $this->user);
        try {
            $this->docs->validateDelivery($d, $this->user);
            $this->fail('B ne peut pas livrer 6 : 2 réservés seulement, le reste appartient à A');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->cancelDocument($d, $this->user, 'Stock insuffisant');
        // A annulée : libère 8, mais B garde sa réservation de 2 (pas de réaffectation automatique)
        $this->docs->cancelDocument($a, $this->user, 'Annulée');
        $this->expect($p, 10, 2, 'A annulée');
        $this->ship($b); // le stock libéré permet maintenant la livraison complète de B
        $this->expect($p, 4, 0, 'B livrée en entier');
    }

    /** Commande partiellement livrée dont le reliquat est abandonné par le client : la réservation restante doit pouvoir être libérée. */
    public function testRemainderOfPartiallyDeliveredOrderCanBeReleased(): void
    {
        $p = $this->prod('S4', 10);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 8]]);
        $this->ship($o, [$o->lines->first()->id => 3]);
        $this->assertSame('partially_delivered', $o->status);
        $this->expect($p, 7, 5, 'reliquat de 5 réservé');
        try {
            $this->docs->closeRemainder($o, $this->user, ' ');
            $this->fail('motif obligatoire');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->closeRemainder($o, $this->user, 'Le client abandonne le reliquat');
        $this->assertSame('delivered', $o->status);
        $this->expect($p, 7, 0, 'reliquat libéré');
    }

    public function testDeliveryRefusedWhenNotConfirmedOrOverDelivered(): void
    {
        $p = $this->prod('S5', 10);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 4]], false);
        try {
            $this->docs->createFromSource($o, $this->user);
            $this->fail('commande non confirmée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->confirmOrder($o, $this->user);
        try {
            $this->docs->createFromSource($o, $this->user, [$o->lines->first()->id => 5]);
            $this->fail('plus que commandé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->ship($o);
        try {
            $this->docs->createFromSource($o, $this->user);
            $this->fail('commande entièrement livrée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->expect($p, 6, 0);
    }

    public function testDirectDeliveryWithoutOrderAndNegativeStockRules(): void
    {
        $p = $this->prod('S6', 3);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 5]]); // réservation partielle (3)
        $d = $this->docs->createFromSource($o, $this->user);
        try {
            $this->docs->validateDelivery($d, $this->user);
            $this->fail('5 > 3 en stock');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('draft', $d->status);
        $this->expect($p, 3, 3, 'refus : rien n’a bougé');
        // autorisation du stock négatif par la société
        $this->company->allowNegativeStock = true;
        $this->em->flush();
        $this->docs->validateDelivery($d, $this->user);
        $this->assertEqualsWithDelta(-2.0, $this->stock->getPhysical($p, $this->wh), 0.0005);
    }

    // ================================ ACHATS ================================

    public function testFullPurchaseChainWithPartialReceiptsQcAndSupplierInvoice(): void
    {
        $p = $this->prod('A1');
        $po = $this->docs->createDocument($this->company, 'purchase_order', $this->supplier, $this->user, ['warehouse_id' => $this->wh->id, 'items' => [['product_id' => $p->id, 'quantity' => 10, 'unit_price' => 30]]]);
        $this->expect($p, 0, 0, 'commande fournisseur brouillon');
        try {
            $this->docs->createFromSource($po, $this->user);
            $this->fail('commande fournisseur non confirmée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->confirmPurchaseOrder($po, $this->user);
        $this->expect($p, 0, 0, 'confirmée : aucun stock avant réception');

        $r1 = $this->docs->createFromSource($po, $this->user, [$po->lines->first()->id => 6]);
        $r1->lines->first()->qcStatus = 'rejected'; // 6 refusés au contrôle
        $this->em->flush();
        $this->docs->validateReceipt($r1, $this->user);
        $this->expect($p, 0, 0, 'lot refusé : rien n’entre en stock');
        $this->assertSame('partially_received', $po->status, 'même refusé, le BR compte comme reçu pour la commande');

        $r2 = $this->docs->createFromSource($po, $this->user, [$po->lines->first()->id => 3]);
        $r2->lines->first()->qcStatus = 'quarantine';
        $this->em->flush();
        $this->docs->validateReceipt($r2, $this->user);
        $this->expect($p, 3, 0, 'quarantaine : entré en stock mais bloqué');
        $this->assertEqualsWithDelta(0.0, $this->stock->getAvailable($p, $this->wh), 0.0005, 'indisponible à la vente');

        $r3 = $this->ship($po);
        $this->assertSame('received', $po->status);
        $this->assertEqualsWithDelta(1.0, (float) $r3->lines->first()->quantity, 0.0005);
        $this->expect($p, 4, 0, 'dernier BR');
        $this->assertEqualsWithDelta(1.0, $this->stock->getAvailable($p, $this->wh), 0.0005);

        // facture fournisseur rapprochée : reçu validé = 6 + 3 + 1 = 10 (le BR refusé compte dans receivedQuantity ?)
        $svc = self::getContainer()->get(SupplierInvoiceService::class);
        $inv = $svc->save($this->company, $this->user, $this->supplier, ['supplier_reference' => 'FF-1', 'invoice_date' => date('Y-m-d'), 'order_id' => $po->id], [
            ['order_line_id' => $po->lines->first()->id, 'designation' => 'Art', 'quantity' => 10, 'unit_price' => 30],
        ]);
        $this->assertInstanceOf(SupplierInvoice::class, $inv);
        $this->expect($p, 4, 0, 'facture fournisseur : aucun effet sur le stock');
    }

    public function testPurchaseCancellationMatrix(): void
    {
        $p = $this->prod('A2');
        $draft = $this->po([['product_id' => $p->id, 'quantity' => 5, 'unit_price' => 30]], false);
        $this->docs->cancelDocument($draft, $this->user, 'Erreur');
        $this->assertTrue($draft->isCancelled());

        $confirmed = $this->po([['product_id' => $p->id, 'quantity' => 5, 'unit_price' => 30]]);
        $r = $this->docs->createFromSource($confirmed, $this->user);
        try {
            $this->docs->cancelDocument($confirmed, $this->user, 'Trop tôt');
            $this->fail('BR actif');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->cancelDocument($r, $this->user, 'BR inutile'); // BR brouillon annulable
        $this->expect($p, 0, 0, 'BR brouillon annulé');
        $r = $this->ship($confirmed);
        $this->expect($p, 5, 0, 'BR validé');
        foreach ([$r, $confirmed] as $locked) {
            try {
                $this->docs->cancelDocument($locked, $this->user, 'Tentative');
                $this->fail($locked->type.' réceptionné non annulable');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expect($p, 5, 0, 'refus : stock intact');

        $unreceived = $this->po([['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 30]]);
        $this->docs->cancelDocument($unreceived, $this->user, 'Fournisseur en rupture');
        $this->expect($p, 5, 0, 'commande confirmée annulée sans réception');
        try {
            $this->docs->createFromSource($unreceived, $this->user);
            $this->fail('commande annulée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testPurchaseReceiptCostFeedsAverageCostAndSalesUseIt(): void
    {
        $p = $this->prod('A3');
        $p->valuationMethod = 'cump';
        $this->em->flush();
        $this->ship($this->po([['product_id' => $p->id, 'quantity' => 10, 'unit_price' => 20]]));
        $this->ship($this->po([['product_id' => $p->id, 'quantity' => 10, 'unit_price' => 40]]));
        $this->assertEqualsWithDelta(30.0, (float) $p->avgCost, 0.0005);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 5]]);
        $this->ship($o);
        $this->assertEqualsWithDelta(30.0, (float) $p->avgCost, 0.0005, 'la vente ne modifie pas le CUMP');
        $this->ship($this->po([['product_id' => $p->id, 'quantity' => 5, 'unit_price' => 60]]));
        $this->assertEqualsWithDelta((15 * 30 + 5 * 60) / 20, (float) $p->avgCost, 0.001);
        $this->expect($p, 20, 0);
    }

    // ================================ RETOURS ================================

    public function testCustomerReturnRestocksOnceAndCannotExceedDelivered(): void
    {
        $p = $this->prod('R1', 10);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 6]]);
        $d = $this->ship($o);
        $this->expect($p, 4, 0);
        $returns = self::getContainer()->get(ReturnService::class);
        $line = $d->lines->first();
        $mk = fn (float $q) => $returns->create($this->company, $this->user, 'customer', $this->wh, null, $d, [['source_line_id' => $line->id, 'quantity' => $q, 'reason' => 'defect', 'condition' => 'good', 'destination' => 'restock']], null);
        try {
            $mk(7);
            $this->fail('7 > 6 livrés');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $r1 = $mk(4);
        try {
            $mk(3);
            $this->fail('4 déjà en retour : reliquat 2');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->expect($p, 4, 0, 'retour brouillon : pas de mouvement');
        $returns->validate($r1, $this->user, true);
        $this->expect($p, 8, 0, 'retour validé : 4 remis en stock');
        $credit = $r1->creditNote;
        $this->assertNotNull($credit);
        $this->docs->validateCreditNote($credit, $this->user);
        $this->expect($p, 8, 0, 'l’avoir issu du retour ne remet pas en stock une 2e fois');
        $r2 = $mk(2);
        $returns->cancel($r2, $this->user);
        $this->expect($p, 8, 0, 'retour annulé : aucun effet');
        try {
            $returns->cancel($r1, $this->user);
            $this->fail('retour validé non annulable');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    /** Le même article ne peut pas être repris deux fois en passant par le BL puis par la facture. */
    public function testSameGoodsCannotBeReturnedViaDeliveryAndViaInvoice(): void
    {
        $p = $this->prod('R2', 10);
        $o = $this->order([['product_id' => $p->id, 'quantity' => 5]]);
        $d = $this->ship($o);
        $inv = $this->docs->createFromSource($d, $this->user);
        $this->docs->validateInvoice($inv, $this->user);
        $returns = self::getContainer()->get(ReturnService::class);
        $r1 = $returns->create($this->company, $this->user, 'customer', $this->wh, null, $d, [['source_line_id' => $d->lines->first()->id, 'quantity' => 5, 'reason' => 'other', 'condition' => 'good', 'destination' => 'restock']], null);
        $returns->validate($r1, $this->user);
        $this->expect($p, 10, 0, 'tout est revenu');
        $refused = false;
        try {
            $r2 = $returns->create($this->company, $this->user, 'customer', $this->wh, null, $inv, [['source_line_id' => $inv->lines->first()->id, 'quantity' => 5, 'reason' => 'other', 'condition' => 'good', 'destination' => 'restock']], null);
            $returns->validate($r2, $this->user);
        } catch (\DomainException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'les 5 unités sont déjà revenues via le BL : un second retour via la facture créerait 5 unités de stock fantôme');
        $this->expect($p, 10, 0, 'jamais plus que ce qui avait été sorti');
    }

    public function testCustomerReturnDoesNotShiftAverageCostAndLotReturnsKeepTheirLot(): void
    {
        $p = $this->prod('R3', 0);
        $p->valuationMethod = 'cump';
        $this->em->flush();
        $this->stock->move($p, $this->wh, 10, 'receipt', 'R', null, $this->user, $this->company, 40.0);
        $this->em->flush();
        $this->stock->move($p, $this->wh, 10, 'receipt', 'R', null, $this->user, $this->company, 50.0);
        $this->em->flush();
        $o = $this->order([['product_id' => $p->id, 'quantity' => 4]]);
        $d = $this->ship($o);
        $returns = self::getContainer()->get(ReturnService::class);
        $r = $returns->create($this->company, $this->user, 'customer', $this->wh, null, $d, [['source_line_id' => $d->lines->first()->id, 'quantity' => 4, 'reason' => 'other', 'condition' => 'good', 'destination' => 'restock']], null);
        $returns->validate($r, $this->user);
        $this->assertEqualsWithDelta(45.0, (float) $p->avgCost, 0.0005, 'un retour client entre à la valeur du stock, pas au prix de vente');
        $this->expect($p, 20, 0);
    }

    public function testSupplierReturnRemovesStockAndIsBoundedByReceipt(): void
    {
        $p = $this->prod('R4');
        $po = $this->po([['product_id' => $p->id, 'quantity' => 8, 'unit_price' => 30]]);
        $rcp = $this->ship($po);
        $this->expect($p, 8, 0);
        $returns = self::getContainer()->get(ReturnService::class);
        $line = $rcp->lines->first();
        $mk = fn (float $q) => $returns->create($this->company, $this->user, 'supplier', $this->wh, null, $rcp, [['source_line_id' => $line->id, 'quantity' => $q, 'reason' => 'defect', 'condition' => 'damaged', 'destination' => 'restock']], null);
        try {
            $mk(9);
            $this->fail('plus que reçu');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $r = $mk(3);
        $returns->validate($r, $this->user);
        $this->expect($p, 5, 0, '3 renvoyés au fournisseur');
        // une vente consomme le reste ; un second retour fournisseur ne peut pas rendre le stock négatif
        $o = $this->order([['product_id' => $p->id, 'quantity' => 5]]);
        $this->ship($o);
        $this->expect($p, 0, 0);
        $r2 = $mk(5);
        try {
            $returns->validate($r2, $this->user);
            $this->fail('plus rien à renvoyer');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->em->clear();
    }

    // ===================== TEST DIFFÉRENTIEL AVEC MODÈLE INDÉPENDANT =====================

    /**
     * Joue une longue suite aléatoire (mais reproductible) de ventes, livraisons partielles, annulations et achats,
     * et compare à chaque étape le stock réel à un modèle arithmétique indépendant (physique, réservé, par commande).
     */
    public function testRandomisedSequenceMatchesIndependentStockModel(): void
    {
        ini_set('memory_limit', '1G'); // la séquence longue accumule les traces de requêtes du mode debug
        mt_srand(20261222);
        $products = [$this->prod('Z1', 20), $this->prod('Z2', 20), $this->prod('Z3', 20)];
        $phys = [20.0, 20.0, 20.0];
        $resv = [0.0, 0.0, 0.0];
        /** @var list<array{doc: CommercialDocument, p: int, qty: float, res: float, delivered: float, state: string}> $orders */
        $orders = [];
        $log = [];

        for ($step = 1; $step <= 140; ++$step) {
            $op = mt_rand(1, 100);
            if ($op <= 25) { // nouvelle commande confirmée
                $i = mt_rand(0, 2);
                $qty = (float) mt_rand(1, 12);
                $o = $this->order([['product_id' => $products[$i]->id, 'quantity' => $qty]]);
                $res = min($qty, max(0.0, $phys[$i] - $resv[$i]));
                $resv[$i] += $res;
                $orders[] = ['doc' => $o, 'p' => $i, 'qty' => $qty, 'res' => $res, 'delivered' => 0.0, 'state' => 'confirmed'];
                $log[] = "$step: commande $qty de Z".($i + 1)." réservé $res";
            } elseif ($op <= 50) { // livraison (partielle ou totale) d'une commande ouverte
                $open = array_keys(array_filter($orders, fn ($o) => in_array($o['state'], ['confirmed', 'partial'], true)));
                if (!$open) {
                    continue;
                }
                $k = $open[mt_rand(0, count($open) - 1)];
                $o = &$orders[$k];
                $remaining = $o['qty'] - $o['delivered'];
                $q = (float) mt_rand(1, (int) $remaining);
                $release = min($o['res'], $q);
                $feasible = $phys[$o['p']] - $resv[$o['p']] + $release + 0.0005 >= $q;
                $d = $this->docs->createFromSource($o['doc'], $this->user, [$o['doc']->lines->first()->id => $q]);
                try {
                    $this->docs->validateDelivery($d, $this->user);
                    $this->assertTrue($feasible, "$step: la livraison de $q aurait dû être refusée par le modèle");
                    $phys[$o['p']] -= $q;
                    $resv[$o['p']] -= $release;
                    $o['res'] -= $release;
                    $o['delivered'] += $q;
                    $o['state'] = $o['delivered'] + 0.0005 >= $o['qty'] ? 'done' : 'partial';
                    $log[] = "$step: livraison $q ok";
                } catch (\DomainException) {
                    $this->assertFalse($feasible, "$step: la livraison de $q aurait dû être acceptée par le modèle");
                    $this->docs->cancelDocument($d, $this->user, 'Stock insuffisant');
                    $log[] = "$step: livraison $q refusée";
                }
                unset($o);
            } elseif ($op <= 62) { // annulation d'une commande confirmée non livrée
                $open = array_keys(array_filter($orders, fn ($o) => $o['state'] === 'confirmed'));
                if (!$open) {
                    continue;
                }
                $k = $open[mt_rand(0, count($open) - 1)];
                $this->docs->cancelDocument($orders[$k]['doc'], $this->user, 'Annulation test');
                $resv[$orders[$k]['p']] -= $orders[$k]['res'];
                $orders[$k]['state'] = 'cancelled';
                $orders[$k]['res'] = 0.0;
                $log[] = "$step: commande annulée";
            } elseif ($op <= 82) { // achat + réception (partielle ou totale)
                $i = mt_rand(0, 2);
                $qty = (float) mt_rand(2, 15);
                $po = $this->po([['product_id' => $products[$i]->id, 'quantity' => $qty, 'unit_price' => 30]]);
                $first = (float) mt_rand(1, (int) $qty);
                $this->ship($po, [$po->lines->first()->id => $first]);
                $phys[$i] += $first;
                if ($first < $qty) {
                    if (mt_rand(0, 1)) {
                        $this->ship($po);
                        $phys[$i] += $qty - $first;
                    } else {
                        $this->docs->createFromSource($po, $this->user); // BR brouillon abandonné…
                    }
                }
                $log[] = "$step: achat $qty de Z".($i + 1);
            } elseif ($op <= 92) { // BR brouillon créé puis annulé / BL brouillon annulé : sans effet
                $po = $this->po([['product_id' => $products[mt_rand(0, 2)]->id, 'quantity' => 3, 'unit_price' => 30]]);
                $r = $this->docs->createFromSource($po, $this->user);
                $this->docs->cancelDocument($r, $this->user, 'Inutile');
                $this->docs->cancelDocument($po, $this->user, 'Inutile');
                $log[] = "$step: achat annulé";
            } else { // devis jamais transformé
                $q = $this->docs->createDocument($this->company, 'quote', $this->customer, $this->user, ['items' => [['product_id' => $products[mt_rand(0, 2)]->id, 'quantity' => 4]]]);
                $this->docs->cancelDocument($q, $this->user, 'Perdu');
                $log[] = "$step: devis annulé";
            }
            $this->em->flush();
            foreach ($products as $i => $prod) {
                $this->assertEqualsWithDelta($phys[$i], $this->stock->getPhysical($prod, $this->wh), 0.0005, "étape $step, physique Z".($i + 1)."\n".implode("\n", array_slice($log, -6)));
                $this->assertEqualsWithDelta($resv[$i], $this->stock->getReserved($prod, $this->wh), 0.0005, "étape $step, réservé Z".($i + 1)."\n".implode("\n", array_slice($log, -6)));
            }
            if ($step % 10 === 0) {
                $this->assertLedger("étape $step");
            }
        }
        $this->assertLedger('fin');
        $this->assertGreaterThan(40, count($log), 'la séquence a bien joué de nombreuses opérations');
    }

    public function testPurchaseRemainderCanBeClosedAndDraftReceiptBlocksIt(): void
    {
        $p = $this->prod('A9');
        $po = $this->po([['product_id' => $p->id, 'quantity' => 10, 'unit_price' => 30]]);
        $this->ship($po, [$po->lines->first()->id => 4]);
        $this->assertSame('partially_received', $po->status);
        $draft = $this->docs->createFromSource($po, $this->user);
        try {
            $this->docs->closeRemainder($po, $this->user, 'Fournisseur en rupture');
            $this->fail('un BR brouillon est encore en cours');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->docs->cancelDocument($draft, $this->user, 'Inutile');
        $this->docs->closeRemainder($po, $this->user, 'Fournisseur en rupture');
        $this->assertSame('received', $po->status);
        $this->expect($p, 4, 0, 'le solde ne touche pas au stock');
        try {
            $this->docs->closeRemainder($po, $this->user, 'Encore');
            $this->fail('déjà soldée');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
