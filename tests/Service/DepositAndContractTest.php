<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\DocumentLine;
use App\Entity\User;
use App\Service\ContractService;
use App\Service\DocumentService;
use App\Service\InvoiceService;
use App\Tests\DatabaseTestCase;

class DepositAndContractTest extends DatabaseTestCase
{
    private \App\Entity\Company $c;
    private User $user;
    private CommercialDocument $order;
    private DocumentLine $orderLine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company();
        $this->user = new User();
        $this->user->email = 'u@t.io';
        $this->user->name = 'U';
        $this->user->password = 'x';
        $this->user->company = $this->c;
        $this->em->persist($this->user);
        $m = new CompanyMembership();
        $m->user = $this->user;
        $m->company = $this->c;
        $m->role = 'admin';
        $this->em->persist($m);
        $customer = $this->customer($this->c);
        $p = $this->product($this->c, 'P1', '100.000');
        $p->type = 'service';
        $this->order = $this->doc('order', 'CMD-1', 'confirmed', $customer);
        $this->orderLine = $this->line($this->order, $p, '10.000', '100.000');
        $this->order->recalculate();
        $this->em->flush();
    }

    private function doc(string $type, string $number, string $status, $customer): CommercialDocument
    {
        $d = new CommercialDocument();
        $d->company = $this->c;
        $d->type = $type;
        $d->number = $number;
        $d->status = $status;
        $d->thirdParty = $customer;
        $d->owner = $this->user;
        $this->em->persist($d);

        return $d;
    }

    private function line(CommercialDocument $d, $product, string $qty, string $price): DocumentLine
    {
        $l = new DocumentLine();
        $l->product = $product;
        $l->designation = 'Article';
        $l->quantity = $qty;
        $l->unitPrice = $price;
        $l->taxRate = '20.00';
        $l->calculate();
        $d->addLine($l);
        $this->em->persist($l);

        return $l;
    }

    public function testDepositByPercentSplitsByVatAndIsCapped(): void
    {
        $docs = static::getContainer()->get(DocumentService::class);
        $dep = $docs->createDepositInvoice($this->order, $this->user, 30, null);

        $this->assertSame('deposit', $dep->invoiceKind);
        $this->assertSame('Facture d’acompte', $dep->getTypeLabel());
        $this->assertEqualsWithDelta(360.0, (float) $dep->total, 0.001); // 30 % de 1 200 TTC
        $this->assertSame(360.0, $docs->getDepositTotal($this->order));

        $this->expectException(\DomainException::class);
        $docs->createDepositInvoice($this->order, $this->user, 80, null); // 30 + 80 > 100
    }

    public function testDepositRequiresConfirmedOrder(): void
    {
        $this->order->status = 'draft';
        $this->expectException(\DomainException::class);
        static::getContainer()->get(DocumentService::class)->createDepositInvoice($this->order, $this->user, 10, null);
    }

    public function testFinalInvoiceDeductsValidatedDepositOnce(): void
    {
        $docs = static::getContainer()->get(DocumentService::class);
        $dep = $docs->createDepositInvoice($this->order, $this->user, 25, null);
        $dep->status = 'validated';
        $delivery = $this->doc('delivery', 'BL-1', 'validated', $this->order->thirdParty);
        $delivery->parent = $this->order;
        $dl = $this->line($delivery, $this->orderLine->product, '10.000', '100.000');
        $dl->sourceLine = $this->orderLine;
        $delivery->recalculate();
        $this->em->flush();

        $final = $docs->createFromSource($delivery, $this->user);

        $this->assertEqualsWithDelta(300.0, (float) $final->depositsApplied, 0.001); // 25 % de 1 200
        $this->assertSame([$dep->id], $final->appliedDeposits);
        $inv = static::getContainer()->get(InvoiceService::class);
        $final->status = 'validated';
        $this->assertSame(900.0, $inv->getBalance($final)); // 1 200 − 300
    }

    public function testProformaNumberIsIssuedOnce(): void
    {
        $docs = static::getContainer()->get(DocumentService::class);
        $a = $docs->issueProforma($this->order)->proformaNumber;
        $b = $docs->issueProforma($this->order)->proformaNumber;

        $this->assertStringStartsWith('PRO-', $a);
        $this->assertSame($a, $b);
    }

    public function testContractGeneratesInvoicesAndAdvancesWithMonthEndClamp(): void
    {
        $svc = static::getContainer()->get(ContractService::class);
        $contract = $svc->save($this->c, $this->user, $this->order->thirdParty, [
            'title' => 'Maintenance', 'frequency' => 'monthly', 'start_date' => '2026-01-31', 'payment_terms' => 30,
        ], [['designation' => 'Forfait', 'quantity' => 1, 'unit_price' => 200, 'tax_rate' => 20]]);

        $res = $svc->run($this->user, $this->c, new \DateTimeImmutable('2026-03-15'));

        $this->assertCount(2, $res['invoices']); // échéances du 31/01 et du 28/02 (fin de mois) ; la suivante, le 31/03, n'est pas échue
        $this->assertSame('2026-03-31', $contract->nextInvoiceDate->format('Y-m-d'));
    }
}
