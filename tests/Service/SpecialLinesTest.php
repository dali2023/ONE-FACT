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
}
