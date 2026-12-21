<?php

namespace App\Tests\Service;

use App\Service\ReportCenterService;
use App\Tests\DatabaseTestCase;

class ReportCenterTest extends DatabaseTestCase
{
    public function testAllReportsRunOnEmptyAndFilledCompany(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c, 'W1');
        $p = $this->product($c, 'R1', '10.000');
        $this->em->flush();
        $svc = self::getContainer()->get(ReportCenterService::class);
        foreach (ReportCenterService::reports() as $key => $def) {
            foreach (array_keys($def['groups']) as $g) {
                $f = ['from' => new \DateTimeImmutable('-30 days'), 'to' => new \DateTimeImmutable('today'), 'group' => $g, 'party' => null, 'category' => null, 'product' => null, 'brand' => null, 'owner' => null, 'warehouse' => null, 'from_wh' => null, 'to_wh' => null, 'status' => null, 'source' => 'order', 'mtype' => null];
                $r = $svc->run($key, $c, $f);
                $this->assertArrayHasKey('columns', $r, "$key/$g");
                foreach ($r['rows'] as $row) {
                    $this->assertCount(count($r['columns']), $row, "$key/$g");
                }
            }
        }
        $this->assertNotNull($w);
    }
}
