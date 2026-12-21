<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\StockLevel;
use App\Entity\User;
use App\Service\PosService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

class PosTest extends DatabaseTestCase
{
    public function testCounterSaleWithLoyalty(): void
    {
        $c = $this->company();
        $c->loyaltyEnabled = true;
        $c->loyaltyAmountPerPoint = '10.00';
        $c->loyaltyPointValue = '0.500';
        $u = new User();
        $u->email = 'pos@t.io';
        $u->name = 'Caissier';
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);
        $w = $this->warehouse($c, 'W1');
        $p = $this->product($c, 'PX', '10.000');
        $p->taxRate = '0.00';
        $cust = $this->customer($c, 'C-POS');
        $cust->loyaltyPoints = 4;
        $this->em->flush();
        self::getContainer()->get(StockService::class)->move($p, $w, 50, 'adjustment', 'T', 'init', $u, $c, 5.0);

        $pos = self::getContainer()->get(PosService::class);
        $s = $pos->open($c, $u, $w, 100);
        $inv = $pos->sell($s, $u, $cust, [['product_id' => $p->id, 'quantity' => 5]], ['especes' => 60], 4);
        $this->assertSame('paid', $inv->status);
        $this->assertEqualsWithDelta(50.0, (float) $inv->total, 0.01);
        // 4 points utilisés (2.00) puis 50/10 = 5 points gagnés → 5
        $this->assertSame(5, $cust->loyaltyPoints);
        $this->assertEqualsWithDelta(100 + 48.0, $pos->expectedCash($s), 0.01);
        $pos->close($s, 148.0, null);
        $this->assertEqualsWithDelta(0.0, (float) $s->getVariance(), 0.001);
        $level = $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $p, 'warehouse' => $w]);
        $this->assertEqualsWithDelta(45.0, $level->getQuantityFloat(), 0.001);
    }
}
