<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\SupplierOffer;
use App\Entity\User;
use App\Service\PurchaseRequestService;
use App\Service\StockService;
use App\Service\StockTransferService;
use App\Service\SupplierOfferService;
use App\Service\ThirdPartyImportService;
use App\Tests\DatabaseTestCase;

class PurchaseComplementsTest extends DatabaseTestCase
{
    private function user($c, string $email, string $role): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = $role;
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = $role;
        $this->em->persist($m);

        return $u;
    }

    public function testPurchaseRequestThresholds(): void
    {
        $c = $this->company();
        $c->purchaseAutoApproveBelow = '100.00';
        $c->purchaseBuyerLimit = '1000.00';
        $buyer = $this->user($c, 'b@t.io', 'achat');
        $requester = $this->user($c, 'r@t.io', 'commercial');
        $direction = $this->user($c, 'd@t.io', 'direction');
        $p = $this->product($c);
        $this->em->flush();
        $svc = self::getContainer()->get(PurchaseRequestService::class);

        $small = $svc->create($c, $requester, [['product_id' => $p->id, 'quantity' => 5, 'cost' => 10]], null, null, null);
        $svc->transition($small, 'submitted', $requester);
        $this->assertSame('approved', $small->status, '50 ≤ 100 : approbation automatique');

        $mid = $svc->create($c, $requester, [['product_id' => $p->id, 'quantity' => 50, 'cost' => 10]], null, null, null);
        $svc->transition($mid, 'submitted', $requester);
        $this->assertSame('submitted', $mid->status);
        $svc->transition($mid, 'approved', $buyer);
        $this->assertSame('approved', $mid->status, '500 ≤ plafond acheteur');

        $big = $svc->create($c, $requester, [['product_id' => $p->id, 'quantity' => 500, 'cost' => 10]], null, null, null);
        $svc->transition($big, 'submitted', $requester);
        try {
            $svc->transition($big, 'approved', $buyer);
            $this->fail('5000 > plafond acheteur');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $svc->transition($big, 'approved', $direction);
        $this->assertSame('approved', $big->status);
    }

    public function testTransferValidationReservesSourceStock(): void
    {
        $c = $this->company();
        $from = $this->warehouse($c, 'D1');
        $to = $this->warehouse($c, 'D2');
        $u = $this->user($c, 'a@t.io', 'admin');
        $v = $this->user($c, 'v@t.io', 'direction');
        $p = $this->product($c);
        $this->em->flush();
        $stock = self::getContainer()->get(StockService::class);
        $stock->move($p, $from, 10, 'entry', 'T', null, null, $c);
        $this->em->flush();
        $svc = self::getContainer()->get(StockTransferService::class);
        $t = $svc->create($c, $u, $from, $to, [['product' => $p, 'variant' => null, 'quantity' => 6.0]], null);
        $svc->transition($t, 'requested', $u);
        $svc->transition($t, 'validated', $v);
        $this->assertEqualsWithDelta(4.0, $stock->getAvailable($p, $from), 0.001);
        $svc->transition($t, 'prepared', $v);
        $svc->ship($t, $v);
        $this->assertEqualsWithDelta(4.0, $stock->getPhysical($p, $from), 0.001);
        $this->assertEqualsWithDelta(4.0, $stock->getAvailable($p, $from), 0.001, 'la réservation est consommée à l’expédition');

        $t2 = $svc->create($c, $u, $from, $to, [['product' => $p, 'variant' => null, 'quantity' => 5.0]], null);
        $svc->transition($t2, 'requested', $u);
        $this->expectException(\DomainException::class);
        $svc->transition($t2, 'validated', $v);
    }

    public function testBestOfferRespectsValidityAndMinQuantity(): void
    {
        $c = $this->company();
        $p = $this->product($c);
        $s1 = $this->customer($c, 'F1');
        $s1->type = 'supplier';
        $s2 = $this->customer($c, 'F2');
        $s2->type = 'supplier';
        foreach ([[$s1, '9.000', '1', '+30 days'], [$s2, '8.000', '100', '+30 days'], [$s2, '5.000', '1', '-1 day']] as [$s, $price, $min, $valid]) {
            $o = new SupplierOffer();
            $o->company = $c;
            $o->product = $p;
            $o->supplier = $s;
            $o->unitPrice = $price;
            $o->minQuantity = $min;
            $o->validUntil = new \DateTimeImmutable($valid);
            $this->em->persist($o);
        }
        $this->em->flush();
        $svc = self::getContainer()->get(SupplierOfferService::class);
        $this->assertSame('9.000', $svc->ranked($p, 10)[0]->unitPrice);
        $this->assertSame('8.000', $svc->ranked($p, 100)[0]->unitPrice);
    }

    public function testThirdPartyImportDetectsDuplicatesAndErrors(): void
    {
        $c = $this->company();
        $this->customer($c, 'C9')->email = 'dup@x.io';
        $this->em->flush();
        $svc = self::getContainer()->get(ThirdPartyImportService::class);
        $headers = ['Nom', 'Type', 'Email'];
        $map = $svc->suggestMapping($headers);
        $this->assertSame(['name' => 0, 'type' => 1, 'email' => 2], $map);
        $plan = $svc->analyze($c, [
            ['Alpha', 'client', 'a@x.io'],
            ['Beta', 'fournisseur', 'dup@x.io'],
            ['', 'client', ''],
            ['Gamma', 'martien', ''],
            ['Alpha bis', 'client', 'a@x.io'],
        ], $map, 'customer');
        $this->assertCount(1, $plan['create']);
        $this->assertCount(2, $plan['duplicates']);
        $this->assertCount(2, $plan['errors']);
        $this->assertSame(1, $svc->execute($c, $this->user($c, 'i@t.io', 'admin'), $plan['create'], 'f.csv'));
    }
}
