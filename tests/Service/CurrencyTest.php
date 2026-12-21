<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\User;
use App\Service\CurrencyService;
use App\Service\DocumentService;
use App\Tests\DatabaseTestCase;

class CurrencyTest extends DatabaseTestCase
{
    public function testRatesByDateAndForeignCurrencyDocument(): void
    {
        $c = $this->company();
        $svc = self::getContainer()->get(CurrencyService::class);
        $svc->save($c, 'usd', 'Dollar', 0.90, new \DateTimeImmutable('-10 days'));
        $svc->save($c, 'USD', 'Dollar', 0.95, new \DateTimeImmutable('today'));
        $this->assertSame(1.0, $svc->rateFor($c, $c->currency));
        $this->assertEqualsWithDelta(0.90, $svc->rateFor($c, 'USD', new \DateTimeImmutable('-5 days')), 1e-9);
        $this->assertEqualsWithDelta(0.95, $svc->rateFor($c, 'USD'), 1e-9);
        $this->assertContains('USD', $svc->codes($c));

        $u = new User();
        $u->email = 'c@t.io';
        $u->name = 'C';
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);
        $p = $this->product($c);
        $cust = $this->customer($c);
        $this->em->flush();
        $docs = self::getContainer()->get(DocumentService::class);
        $d = $docs->createDocument($c, 'quote', $cust, $u, ['currency' => 'USD', 'items' => [['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 100, 'tax_rate' => 0]]]);
        $this->assertSame('USD', $d->currency);
        $this->assertEqualsWithDelta(200.0, (float) $d->total, 0.001);
        $this->assertEqualsWithDelta(190.0, (float) $d->totalBase, 0.001);

        $this->expectException(\DomainException::class);
        $docs->createDocument($c, 'quote', $cust, $u, ['currency' => 'JPY', 'items' => []]);
    }
}
