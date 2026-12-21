<?php

namespace App\Tests\Service;

use App\Entity\AuditLog;
use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\DocumentLine;
use App\Entity\PriceRule;
use App\Entity\StockHold;
use App\Entity\User;
use App\Service\AuditService;
use App\Service\ControlService;
use App\Service\DocumentService;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;

class PartialPointsTest extends DatabaseTestCase
{
    private function user($c): User
    {
        $u = new User();
        $u->email = 'q'.random_int(1, 9999).'@t.io';
        $u->name = 'Q';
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

    public function testReceiptQualityControl(): void
    {
        $c = $this->company();
        $u = $this->user($c);
        $w = $this->warehouse($c, 'W1');
        $good = $this->product($c, 'G1', '10.000');
        $bad = $this->product($c, 'B1', '10.000');
        $iso = $this->product($c, 'I1', '10.000');
        $sup = $this->customer($c, 'F1');
        $sup->type = 'supplier';
        $r = new CommercialDocument();
        $r->company = $c;
        $r->type = 'receipt';
        $r->number = 'REC-1';
        $r->status = 'draft';
        $r->thirdParty = $sup;
        $r->warehouse = $w;
        $this->em->persist($r);
        foreach ([[$good, 'accepted'], [$bad, 'rejected'], [$iso, 'quarantine']] as $i => [$p, $qc]) {
            $l = new DocumentLine();
            $l->document = $r;
            $l->product = $p;
            $l->designation = $p->name;
            $l->quantity = '5.000';
            $l->unitPrice = '10.000';
            $l->qcStatus = $qc;
            $l->position = $i;
            $r->lines->add($l);
        }
        $this->em->flush();
        self::getContainer()->get(DocumentService::class)->validateReceipt($r, $u);
        $stock = self::getContainer()->get(StockService::class);
        $this->assertEqualsWithDelta(5.0, $stock->getAvailable($good, $w), 0.001);
        $this->assertEqualsWithDelta(0.0, $stock->getAvailable($bad, $w), 0.001);
        $this->assertEqualsWithDelta(0.0, $stock->getAvailable($iso, $w), 0.001, 'quarantaine : non disponible');
        $this->assertCount(1, $this->em->getRepository(StockHold::class)->findBy(['product' => $iso]));
    }

    public function testAuditChainAndImmutability(): void
    {
        $c = $this->company();
        $this->em->flush();
        $audit = self::getContainer()->get(AuditService::class);
        $a = $audit->log('create', 'x', 1, 'un', [], null, $c);
        $audit->log('create', 'x', 2, 'deux', ['k' => 1], null, $c);
        $a->summary = "falsifié";
        try {
            $this->em->flush();
            $this->fail('La modification aurait dû être refusée.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('non modifiable', $e->getMessage());
        }
        $this->em->clear();
        $this->assertSame([null, 2], $audit->verify($c));
        $this->em->getConnection()->executeStatement("UPDATE audit_log SET summary = 'falsifié' WHERE entity_id = 1");
        $this->assertSame($a->id, $audit->verify($c)[0]);
    }

    public function testExpiredPriceWarning(): void
    {
        $c = $this->company();
        $cust = $this->customer($c, 'C-EXP');
        $p = $this->product($c, 'EX1', '100.000');
        $r = new PriceRule();
        $r->company = $c;
        $r->name = 'Soldes';
        $r->product = $p;
        $r->discountPercent = '20.00';
        $r->endDate = new \DateTimeImmutable('-10 days');
        $this->em->persist($r);
        $d = new CommercialDocument();
        $d->company = $c;
        $d->type = 'quote';
        $d->number = 'DEV-1';
        $d->status = 'draft';
        $d->thirdParty = $cust;
        $this->em->persist($d);
        $l = new DocumentLine();
        $l->document = $d;
        $l->product = $p;
        $l->designation = 'x';
        $l->quantity = '1.000';
        $l->unitPrice = '100.000';
        $l->discountPercent = '20.00';
        $d->lines->add($l);
        $this->em->flush();
        $codes = array_column(self::getContainer()->get(ControlService::class)->analyze($d), 'code');
        $this->assertContains('expired_price', $codes);
        $l->discountPercent = '0.00';
        $this->assertNotContains('expired_price', array_column(self::getContainer()->get(ControlService::class)->analyze($d), 'code'));
    }
}
