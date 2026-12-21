<?php

namespace App\Tests\Service;

use App\Service\StockService;
use App\Tests\DatabaseTestCase;

class StockServiceTest extends DatabaseTestCase
{
    private function stock(): StockService
    {
        return static::getContainer()->get(StockService::class);
    }

    public function testEntryThenExitUpdatesLevelAndRecordsMovements(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();

        $this->stock()->move($p, $w, 10, 'entry', 'T-1', null, null, $c);
        $this->stock()->move($p, $w, -4, 'exit', 'T-2', null, null, $c);
        $this->em->flush();

        $this->assertSame(6.0, $this->stock()->getPhysical($p, $w));
        $this->assertCount(2, $this->em->getRepository(\App\Entity\StockMovement::class)->findAll());
    }

    public function testInsufficientStockIsRefused(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();
        $this->stock()->move($p, $w, 3, 'entry', 'T-1', null, null, $c);
        $this->em->flush();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/Stock insuffisant/');
        $this->stock()->move($p, $w, -5, 'exit', 'T-2', null, null, $c);
    }

    public function testNegativeStockAllowedWhenCompanySettingEnabled(): void
    {
        $c = $this->company();
        $c->allowNegativeStock = true;
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();

        $this->stock()->move($p, $w, -2, 'exit', 'T-1', null, null, $c);
        $this->em->flush();

        $this->assertSame(-2.0, $this->stock()->getPhysical($p, $w));
    }

    public function testServiceProductsDoNotMoveStock(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $p->type = 'service';
        $this->em->flush();

        $this->assertNull($this->stock()->move($p, $w, 5, 'entry', 'T-1', null, null, $c));
    }

    public function testReservationReducesAvailableButNotPhysical(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();
        $this->stock()->move($p, $w, 10, 'entry', 'T-1', null, null, $c);
        $this->stock()->reserve($p, $w, 4);
        $this->em->flush();

        $this->assertSame(10.0, $this->stock()->getPhysical($p, $w));
        $this->assertSame(6.0, $this->stock()->getAvailable($p, $w));
    }
}
