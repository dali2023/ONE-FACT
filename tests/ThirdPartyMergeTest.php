<?php

namespace App\Tests;

use App\Entity\ThirdParty;
use App\Service\ThirdPartyMergeService;

class ThirdPartyMergeTest extends DatabaseTestCase
{
    public function testDetectAndMerge(): void
    {
        $c = $this->company();
        $a = $this->customer($c, 'C-A');
        $b = $this->customer($c, 'C-B');
        $a->name = 'Société Dupont';
        $b->name = 'SOCIETE DUPONT';
        $b->contactName = 'Marie';
        $this->em->flush();
        $svc = self::getContainer()->get(ThirdPartyMergeService::class);
        $groups = $svc->findDuplicates($c);
        $this->assertNotEmpty($groups);
        $bid = $b->id;
        $svc->merge($a, $b);
        $this->em->clear();
        $this->assertNull($this->em->getRepository(ThirdParty::class)->find($bid));
        $kept = $this->em->getRepository(ThirdParty::class)->find($a->id);
        $this->assertCount(1, $kept->contacts);
    }
}
