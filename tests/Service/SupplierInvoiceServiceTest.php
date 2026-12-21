<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\DocumentLine;
use App\Entity\SupplierInvoice;
use App\Entity\ThirdParty;
use App\Entity\User;
use App\Service\SupplierInvoiceService;
use App\Tests\DatabaseTestCase;

class SupplierInvoiceServiceTest extends DatabaseTestCase
{
    private \App\Entity\Company $c;
    private ThirdParty $supplier;
    private CommercialDocument $po;
    private DocumentLine $poLine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company();
        $this->supplier = $this->customer($this->c, 'F1');
        $this->supplier->type = 'supplier';
        $p = $this->product($this->c);
        $this->po = $this->doc('purchase_order', 'BCF-1', 'confirmed');
        $this->poLine = $this->line($this->po, $p, '10.000', '100.000');
        $rec = $this->doc('receipt', 'BR-1', 'validated');
        $rec->parent = $this->po;
        $rl = $this->line($rec, $p, '6.000', '100.000');
        $rl->sourceLine = $this->poLine;
        $this->em->flush();
    }

    private function doc(string $type, string $number, string $status): CommercialDocument
    {
        $d = new CommercialDocument();
        $d->company = $this->c;
        $d->type = $type;
        $d->number = $number;
        $d->status = $status;
        $d->thirdParty = $this->supplier;
        $this->em->persist($d);

        return $d;
    }

    private function line(CommercialDocument $d, $product, string $qty, string $price): DocumentLine
    {
        $l = new DocumentLine();
        $l->document = $d;
        $l->product = $product;
        $l->designation = 'Article';
        $l->quantity = $qty;
        $l->unitPrice = $price;
        $d->lines->add($l);
        $this->em->persist($l);

        return $l;
    }

    private function user(string $role, string $email): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = $role;
        $u->password = 'x';
        $u->company = $this->c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $this->c;
        $m->role = $role;
        $this->em->persist($m);
        $this->em->flush();

        return $u;
    }

    private function svc(): SupplierInvoiceService
    {
        return static::getContainer()->get(SupplierInvoiceService::class);
    }

    private function invoice(string $ref, float $qty, float $price, ?User $by = null): SupplierInvoice
    {
        return $this->svc()->save($this->c, $by ?? $this->user('achat', 'a'.random_int(1, 99999).'@t.io'), $this->supplier, [
            'supplier_reference' => $ref, 'invoice_date' => '2026-03-01', 'order_id' => $this->po->id,
        ], [['order_line_id' => $this->poLine->id, 'quantity' => $qty, 'unit_price' => $price, 'tax_rate' => 20]]);
    }

    public function testProposedLinesAreReceivedMinusInvoiced(): void
    {
        $this->assertSame(6.0, $this->svc()->proposedLines($this->po)[0]['quantity']);
        $this->invoice('F-1', 4, 100);
        $this->assertSame(2.0, $this->svc()->proposedLines($this->po)[0]['quantity']);
    }

    public function testExactMatchIsConformAndTotalsComputed(): void
    {
        $i = $this->invoice('F-1', 6, 100);

        $this->assertSame('matched', $i->matchStatus);
        $this->assertSame('600.000', $i->subtotal);
        $this->assertSame('720.000', $i->total);
    }

    public function testQuantityAboveReceivedIsDiscrepancy(): void
    {
        $i = $this->invoice('F-1', 8, 100);

        $this->assertSame('discrepancy', $i->matchStatus);
        $this->assertStringContainsString('supérieure au reçu', $i->matchReport[0]['message']);
    }

    public function testPriceToleranceIsApplied(): void
    {
        $this->assertSame('matched', $this->invoice('F-1', 3, 101.5)->matchStatus);   // +1,5 % : toléré (2 %)
        $this->assertSame('discrepancy', $this->invoice('F-2', 3, 110)->matchStatus); // +10 %
    }

    public function testPreviousInvoicesReduceBillableQuantity(): void
    {
        $this->invoice('F-1', 4, 100);

        $this->assertSame('matched', $this->invoice('F-3', 2, 100)->matchStatus);       // 4 + 2 = 6 reçus
        $this->assertSame('discrepancy', $this->invoice('F-2', 1, 100)->matchStatus);  // plus rien à facturer
    }

    public function testDuplicateSupplierReferenceIsRejected(): void
    {
        $this->invoice('F-1', 1, 100);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/Doublon/');
        $this->invoice('F-1', 1, 100);
    }

    public function testDiscrepancyNeedsDirectionOverrideWithReason(): void
    {
        $achat = $this->user('achat', 'ach@t.io');
        $dir = $this->user('direction', 'dir@t.io');
        $i = $this->invoice('F-1', 8, 100, $achat);
        $this->svc()->submit($i, $achat);
        $this->assertSame('to_review', $i->status);

        try {
            $this->svc()->approve($i, $achat, 'ok quand même');
            $this->fail('Un acheteur ne doit pas pouvoir déroger.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('direction', $e->getMessage());
        }
        try {
            $this->svc()->approve($i, $dir, ' ');
            $this->fail('Le motif est obligatoire.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('motif', $e->getMessage());
        }
        $this->svc()->approve($i, $dir, 'Livraison complémentaire confirmée par téléphone');
        $this->assertSame('approved', $i->status);
        $this->assertSame($dir->id, $i->approvedBy->id);
    }

    public function testConformInvoiceIsApprovedOnSubmitAndPaidInTwoInstalments(): void
    {
        $achat = $this->user('achat', 'ach@t.io');
        $i = $this->invoice('F-1', 6, 100, $achat);
        $this->svc()->submit($i, $achat);
        $this->assertSame('approved', $i->status);

        $this->svc()->pay($i, $achat, 400, 'VIR-1');
        $this->assertSame('partially_paid', $i->status);
        $this->svc()->pay($i, $achat, 320, null);
        $this->assertSame('paid', $i->status);

        $this->expectException(\DomainException::class);
        $this->svc()->pay($i, $achat, 1, null);
    }

    public function testOverpaymentIsRefused(): void
    {
        $achat = $this->user('achat', 'ach@t.io');
        $i = $this->invoice('F-1', 6, 100, $achat);
        $this->svc()->submit($i, $achat);

        $this->expectException(\DomainException::class);
        $this->svc()->pay($i, $achat, 721, null);
    }

    public function testLineOutsideOrderIsFlagged(): void
    {
        $i = $this->svc()->save($this->c, $this->user('achat', 'x@t.io'), $this->supplier, [
            'supplier_reference' => 'F-9', 'invoice_date' => '2026-03-01', 'order_id' => $this->po->id,
        ], [['designation' => 'Frais divers', 'quantity' => 1, 'unit_price' => 50, 'tax_rate' => 20]]);

        $this->assertSame('discrepancy', $i->matchStatus);
        $this->assertStringContainsString('hors commande', $i->matchReport[0]['message']);
    }
}
