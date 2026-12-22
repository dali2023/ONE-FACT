<?php

namespace App\Tests\Service;

use App\Service\IndicatorService;
use App\Service\InsightService;
use App\Service\QueryAssistantService;
use App\Tests\DatabaseTestCase;

class InsightTest extends DatabaseTestCase
{
    public function testQueryAssistantUnderstandsFrench(): void
    {
        $a = new QueryAssistantService();
        $now = new \DateTimeImmutable('2026-12-22');
        $r = $a->interpret('Bénéfice par article cette année', $now);
        $this->assertSame('app_report_center', $r['route']);
        $this->assertSame(['key' => 'sales_profit', 'group' => 'product', 'from' => '2026-01-01', 'to' => '2026-12-22'], $r['params']);
        $r = $a->interpret('achats par fournisseur le mois dernier', $now);
        $this->assertSame('purchases', $r['params']['key']);
        $this->assertSame('2026-11-01', $r['params']['from']);
        $this->assertSame('2026-11-30', $r['params']['to']);
        $this->assertSame('risk', $a->interpret('clients à risque', $now)['params']['tab']);
        $this->assertSame('stock_status', $a->interpret('stock par dépôt', $now)['params']['key']);
        $this->assertNull($a->interpret('blabla', $now));
    }

    public function testInsightsRunOnEmptyCompany(): void
    {
        $c = $this->company();
        $this->em->flush();
        $i = self::getContainer()->get(InsightService::class);
        $this->assertSame([], $i->reorderForecast($c));
        $this->assertSame([], $i->paymentRisk($c));
        $this->assertSame([], $i->recommendations($c));
        $this->assertIsArray($i->anomalies($c));
        $s = $i->dailySummary($c);
        $this->assertNotEmpty($s['lines']);
        $g = self::getContainer()->get(IndicatorService::class)->domains($c);
        $this->assertCount(6, $g);
    }
}
