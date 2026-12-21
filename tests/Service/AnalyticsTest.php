<?php

namespace App\Tests\Service;

use App\Service\AnalyticsService;
use App\Tests\DatabaseTestCase;

class AnalyticsTest extends DatabaseTestCase
{
    public function testPeriods(): void
    {
        [$f, $t] = AnalyticsService::resolvePeriod('custom', '2026-03-01', '2026-03-31');
        $this->assertSame('2026-03-01', $f->format('Y-m-d'));
        $this->assertSame('2026-04-01', $t->format('Y-m-d'));
        [$pf, $pt] = AnalyticsService::comparePeriod('previous', $f, $t);
        $this->assertSame('2026-01-29', $pf->format('Y-m-d'));
        $this->assertSame('2026-03-01', $pt->format('Y-m-d'));
        $this->assertNull(AnalyticsService::comparePeriod('none', $f, $t));
    }

    public function testEmptyCompanyDoesNotFail(): void
    {
        $c = $this->company();
        $this->em->flush();
        $a = self::getContainer()->get(AnalyticsService::class);
        $s = $a->sales($c, new \DateTimeImmutable('-30 days'), new \DateTimeImmutable('tomorrow'));
        $this->assertSame(0.0, $s['revenue']);
        $this->assertCount(9, $a->cashForecast($c));
        $this->assertSame(0, $a->snapshot($c)['ruptures']);
    }
}
