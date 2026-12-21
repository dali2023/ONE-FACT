<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\DunningLevel;
use App\Entity\InvoiceDispute;
use App\Entity\PaymentPromise;
use App\Service\DunningService;
use App\Tests\DatabaseTestCase;

class DunningTest extends DatabaseTestCase
{
    private function invoice($c): CommercialDocument
    {
        $d = new CommercialDocument();
        $d->company = $c;
        $d->type = 'invoice';
        $d->number = 'FA-T-1';
        $d->status = 'validated';
        $d->thirdParty = $this->customer($c, 'C-DN');
        $this->em->persist($d);
        $this->em->flush();

        return $d;
    }

    public function testDisputeAndPromiseSuspendReminders(): void
    {
        $c = $this->company();
        $inv = $this->invoice($c);
        $svc = self::getContainer()->get(DunningService::class);
        $today = new \DateTimeImmutable('2026-06-10');
        $this->assertFalse($svc->isSuspended($inv, $today));

        $p = new PaymentPromise();
        $p->company = $c;
        $p->invoice = $inv;
        $p->promisedDate = new \DateTimeImmutable('2026-06-15');
        $this->em->persist($p);
        $this->em->flush();
        $this->assertTrue($svc->isSuspended($inv, $today));
        $this->assertFalse($svc->isSuspended($inv, new \DateTimeImmutable('2026-06-20')));
        $this->assertSame(1, $svc->refreshPromises($c, new \DateTimeImmutable('2026-06-20')));
        $this->assertSame('broken', $p->status);

        $d = new InvoiceDispute();
        $d->company = $c;
        $d->invoice = $inv;
        $d->reason = 'Marchandise endommagée';
        $this->em->persist($d);
        $this->em->flush();
        $this->assertTrue($svc->isSuspended($inv, $today));
        $d->status = 'resolved';
        $this->em->flush();
        $this->assertFalse($svc->isSuspended($inv, $today));
    }

    public function testDefaultLevels(): void
    {
        $c = $this->company();
        self::getContainer()->get(DunningService::class)->seedDefaultLevels($c);
        $this->assertCount(3, $this->em->getRepository(DunningLevel::class)->findBy(['company' => $c]));
    }
}
