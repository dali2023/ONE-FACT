<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\StockLocation;
use App\Entity\User;
use App\Service\LocationService;
use App\Service\StockHoldService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

class StockAdvancedTest extends DatabaseTestCase
{
    private function user($c): User
    {
        $u = new User();
        $u->email = 'a@t.io';
        $u->name = 'A';
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'admin';
        $this->em->persist($m);

        return $u;
    }

    public function testHoldRemovesFromAvailabilityAndScrapExitsStock(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $u = $this->user($c);
        $this->em->flush();
        $stock = self::getContainer()->get(StockService::class);
        $stock->move($p, $w, 10, 'entry', 'T', null, null, $c);
        $this->em->flush();
        $holds = self::getContainer()->get(StockHoldService::class);

        $h = $holds->place($p, null, $w, null, 4, 'quarantine', 'Contrôle qualité', $u);
        $this->assertEqualsWithDelta(6.0, $stock->getAvailable($p, $w), 0.001);
        try {
            $stock->move($p, $w, -7, 'exit', 'X', null, $u, $c);
            $this->fail('7 > 6 disponibles');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $holds->release($h, $u, 'OK');
        $this->assertEqualsWithDelta(10.0, $stock->getAvailable($p, $w), 0.001);

        $h2 = $holds->place($p, null, $w, null, 3, 'blocked', 'Casse', $u);
        $holds->scrap($h2, $u, null);
        $this->assertEqualsWithDelta(7.0, $stock->getPhysical($p, $w), 0.001);
        $this->assertEqualsWithDelta(7.0, $stock->getAvailable($p, $w), 0.001);
    }

    public function testLotHoldIsSkippedByConsumption(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->tracking = 'lot';
        $u = $this->user($c);
        $this->em->flush();
        $stock = self::getContainer()->get(StockService::class);
        $stock->move($p, $w, 5, 'entry', 'T', null, null, $c, 1.0, null, null, 0.0, null, 'L1', new \DateTimeImmutable('+10 days'));
        $stock->move($p, $w, 5, 'entry', 'T', null, null, $c, 1.0, null, null, 0.0, null, 'L2', new \DateTimeImmutable('+60 days'));
        $this->em->flush();
        $lot1 = $this->em->getRepository(\App\Entity\StockLot::class)->findOneBy(['lotNumber' => 'L1']);
        self::getContainer()->get(StockHoldService::class)->place($p, null, $w, $lot1, 5, 'quarantine', 'Rappel', $u);
        $stock->move($p, $w, -3, 'exit', 'X', null, $u, $c);
        $this->em->flush();
        $this->assertEqualsWithDelta(5.0, (float) $lot1->quantity, 0.001, 'le lot bloqué (péremption la plus proche) est intact');
    }

    public function testLocationsPutAwayMoveAndConsume(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();
        $stock = self::getContainer()->get(StockService::class);
        $stock->move($p, $w, 10, 'entry', 'T', null, null, $c);
        $a = new StockLocation();
        $a->company = $c;
        $a->warehouse = $w;
        $a->code = 'A1';
        $b = clone $a;
        $b->code = 'B1';
        $this->em->persist($a);
        $this->em->persist($b);
        $this->em->flush();
        $loc = self::getContainer()->get(LocationService::class);
        $loc->putAway($a, $p, null, 6);
        $this->assertEqualsWithDelta(4.0, $loc->unallocated($p, null, $w), 0.001);
        $loc->transfer($a, $b, $p, null, 2);
        $this->assertSame(['A1' => 4.0, 'B1' => 2.0], $loc->locationsFor($p, null, $w));
        $stock->move($p, $w, -7, 'exit', 'X', null, null, $c); // 4 non rangés puis 3 des emplacements
        $this->em->flush();
        $this->assertEqualsWithDelta(3.0, array_sum($loc->locationsFor($p, null, $w)), 0.001);
        $this->expectException(\DomainException::class);
        $loc->putAway($a, $p, null, 5);
    }
}
