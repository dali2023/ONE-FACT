<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\User;
use App\Service\DocumentService;
use App\Service\ShipmentService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

class ShipmentServiceTest extends DatabaseTestCase
{
    public function testPickPackShipDeliverFlow(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $u = new User();
        $u->email = 's@t.io';
        $u->name = 'S';
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);
        $p = $this->product($c, 'P1');
        $this->em->flush();
        self::getContainer()->get(StockService::class)->receive($c, $p, $w, $u, ['quantity' => 20, 'unit_cost' => 10]);

        $order = new CommercialDocument();
        $order->company = $c;
        $order->type = 'order';
        $order->number = 'CMD-1';
        $order->status = 'confirmed';
        $order->thirdParty = $this->customer($c);
        $order->warehouse = $w;
        $order->owner = $u;
        $this->em->persist($order);
        $l = new \App\Entity\DocumentLine();
        $l->product = $p;
        $l->designation = 'Article';
        $l->quantity = '10.000';
        $l->unitPrice = '100.000';
        $l->taxRate = '20.00';
        $l->calculate();
        $order->addLine($l);
        $this->em->persist($l);
        $order->recalculate();
        $this->em->flush();

        $svc = self::getContainer()->get(ShipmentService::class);
        $s = $svc->create($order, $u, [$l->id => 6]);
        $this->assertSame('EXP', substr($s->number, 0, 3));
        // 4 restent préparables
        $this->assertEqualsWithDelta(4.0, $svc->preparable($order)[$l->id], 0.001);

        try {
            $svc->markPacked($s);
            $this->fail('Colisage sans prélèvement refusé');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $svc->pick($s, [$s->lines->first()->id => 6]);
        $svc->addPackage($s, '', 12.5, '40x30x20', 'Cartons');
        $svc->markPacked($s);
        $this->assertSame('packed', $s->status);

        $svc->ship($s, $u, null, 'TRK123');
        $this->assertSame('shipped', $s->status);
        $this->assertSame('validated', $s->deliveryNote->status);
        $this->assertEqualsWithDelta(6.0, (float) $s->deliveryNote->lines->first()->quantity, 0.001);
        $stock = self::getContainer()->get(StockService::class);
        $this->assertEqualsWithDelta(14.0, $stock->getPhysical($p, $w), 0.001);
        $this->assertEqualsWithDelta(4.0, $svc->preparable($order)[$l->id], 0.001);

        try {
            $svc->deliver($s, '', null, null);
            $this->fail('Preuve obligatoire');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $svc->deliver($s, 'M. Martin', 'RAS', null);
        $this->assertSame('delivered', $s->status);
    }
}
