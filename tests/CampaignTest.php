<?php

namespace App\Tests;

use App\Entity\Campaign;
use App\Entity\CampaignTarget;
use App\Entity\Competitor;
use App\Entity\Opportunity;
use App\Entity\OpportunityCompetitor;

class CampaignTest extends DatabaseTestCase
{
    public function testCampaignTargetsAndCompetitors(): void
    {
        $c = $this->company();
        $tp = $this->customer($c, 'C-CP');
        $camp = new Campaign();
        $camp->company = $c;
        $camp->name = 'Printemps';
        $t = new CampaignTarget();
        $t->campaign = $camp;
        $t->thirdParty = $tp;
        $camp->targets->add($t);
        $opp = new Opportunity();
        $opp->company = $c;
        $opp->title = 'Test';
        $opp->campaign = $camp;
        $comp = new Competitor();
        $comp->company = $c;
        $comp->name = 'Rival';
        $oc = new OpportunityCompetitor();
        $oc->opportunity = $opp;
        $oc->competitor = $comp;
        $oc->price = '99.00';
        $opp->competitors->add($oc);
        $this->em->persist($camp);
        $this->em->persist($comp);
        $this->em->persist($opp);
        $this->em->flush();
        $this->em->clear();
        $loaded = $this->em->getRepository(Opportunity::class)->find($opp->id);
        $this->assertSame('Printemps', $loaded->campaign->name);
        $this->assertCount(1, $loaded->competitors);
        $this->assertCount(1, $loaded->campaign->targets);
    }
}
