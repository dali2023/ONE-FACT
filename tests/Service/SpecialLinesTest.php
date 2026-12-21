<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\User;
use App\Service\DocumentService;
use App\Tests\DatabaseTestCase;

class SpecialLinesTest extends DatabaseTestCase
{
    private function setUpDoc(): array
    {
        $c = $this->company();
        $u = new User();
        $u->email = 'l@t.io';
        $u->name = 'L';
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);
        $p = $this->product($c, 'P1', '100.000');
        $p2 = $this->product($c, 'P2', '120.000');
        $p->addEquivalent($p2);
        $d = new CommercialDocument();
        $d->company = $c;
        $d->type = 'order';
        $d->number = 'CMD-9';
        $d->thirdParty = $this->customer($c);
        $d->owner = $u;
        $this->em->persist($d);
        $this->em->flush();

        return [$c, $u, $p, $p2, $d];
    }

    public function testFreeShippingAndFeeLines(): void
    {
        [, $u, $p, , $d] = $this->setUpDoc();
        $svc = self::getContainer()->get(DocumentService::class);
        $svc->saveDraft($d, [], [
            ['product_id' => $p->id, 'quantity' => '2', 'unit_price' => '100', 'tax_rate' => '20'],
            ['product_id' => $p->id, 'quantity' => '1', 'unit_price' => '100', 'tax_rate' => '20', 'line_kind' => 'free', 'special_reason' => 'Geste commercial'],
            ['designation' => 'Transport', 'quantity' => '1', 'unit_price' => '15', 'tax_rate' => '20', 'line_kind' => 'shipping', 'product_id' => $p->id],
        ], $u);
        $lines = $d->lines->toArray();
        $this->assertSame('0.000', $lines[1]->unitPrice);
        $this->assertEqualsWithDelta(100.0, (float) $lines[1]->retailValue, 0.001);
        $this->assertNull($lines[2]->product, 'les frais de transport ne touchent pas le stock');
        $this->assertEqualsWithDelta(215.0, (float) $d->subtotal, 0.001);

        $this->expectException(\DomainException::class);
        $svc->saveDraft($d, [], [['product_id' => $p->id, 'quantity' => '1', 'line_kind' => 'free']], $u);
    }

    public function testSubstitutionKeepsTrace(): void
    {
        [, $u, $p, $p2, $d] = $this->setUpDoc();
        $svc = self::getContainer()->get(DocumentService::class);
        $svc->saveDraft($d, [], [['product_id' => $p->id, 'quantity' => '1', 'unit_price' => '100', 'tax_rate' => '20']], $u);
        $line = $d->lines->first();
        $svc->substituteLine($d, $line->id, $p2->id);
        $this->assertSame($p2->id, $line->product->id);
        $this->assertSame($p->id, $line->substitutedProduct->id);
        $this->assertEqualsWithDelta(120.0, (float) $d->subtotal, 0.001);
    }

    public function testBasketDiscountApplyAndRemoveRoundTrip(): void
    {
        [$c, $u, $p, , $d] = $this->setUpDoc();
        $r = new \App\Entity\PriceRule();
        $r->company = $c;
        $r->kind = 'basket';
        $r->name = 'Panier';
        $r->minBasket = '100.00';
        $r->discountPercent = '10.00';
        $this->em->persist($r);
        $svc = self::getContainer()->get(DocumentService::class);
        $svc->saveDraft($d, [], [['product_id' => $p->id, 'quantity' => '2', 'unit_price' => '100', 'discount_percent' => '5', 'tax_rate' => '20']], $u);
        $this->assertNotNull($svc->basketOffer($d));
        $svc->applyBasketDiscount($d);
        $this->assertEqualsWithDelta(14.5, (float) $d->lines->first()->discountPercent, 0.001);
        $this->assertNull($svc->basketOffer($d), 'déjà appliquée');
        $svc->removeBasketDiscount($d);
        $this->assertEqualsWithDelta(5.0, (float) $d->lines->first()->discountPercent, 0.01);
        $this->assertEqualsWithDelta(190.0, (float) $d->subtotal, 0.01);
    }

    public function testBlockModeMakesDiscountAlertOverridable(): void
    {
        [$c, $u, $p, , $d] = $this->setUpDoc();
        $svc = self::getContainer()->get(DocumentService::class);
        $svc->saveDraft($d, [], [['product_id' => $p->id, 'quantity' => '1', 'unit_price' => '100', 'discount_percent' => '30', 'tax_rate' => '20']], $u);
        $controls = self::getContainer()->get(\App\Service\ControlService::class);
        $a = array_values(array_filter($controls->analyze($d), fn ($x) => $x['code'] === 'discount'));
        $this->assertSame('warning', $a[0]['level']);
        $c->controlMode = 'block';
        $c->maxDiscountPercent = '20.00';
        $a = array_values(array_filter($controls->analyze($d), fn ($x) => $x['code'] === 'discount'));
        $this->assertSame('danger', $a[0]['level']);
        $this->assertTrue($a[0]['overridable']);
    }
}
