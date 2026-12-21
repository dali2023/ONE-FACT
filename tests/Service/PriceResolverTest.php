<?php

namespace App\Tests\Service;

use App\Entity\PriceList;
use App\Entity\PriceListLine;
use App\Service\PriceResolver;
use App\Tests\DatabaseTestCase;

class PriceResolverTest extends DatabaseTestCase
{
    public function testStandardPriceWithoutAnyRule(): void
    {
        $c = $this->company();
        $p = $this->product($c, 'P1', '100.000');
        $this->em->flush();

        $r = static::getContainer()->get(PriceResolver::class)->resolve($p, null, 1.0);

        $this->assertSame(100.0, $r['price']);
        $this->assertNull($r['priceList']);
    }

    public function testCustomerContractDiscountApplies(): void
    {
        $c = $this->company();
        $p = $this->product($c);
        $t = $this->customer($c);
        $t->discountPercent = '10.00';
        $this->em->flush();

        $r = static::getContainer()->get(PriceResolver::class)->resolve($p, $t, 1.0);

        $this->assertSame(90.0, $r['price']);
    }

    public function testPriceListQuantityTier(): void
    {
        $c = $this->company();
        $p = $this->product($c);
        $list = new PriceList();
        $list->company = $c;
        $list->code = 'L1';
        $list->name = 'Grossiste';
        $this->em->persist($list);
        foreach (['1.000' => '95.000', '10.000' => '80.000'] as $min => $price) {
            $line = new PriceListLine();
            $line->priceList = $list;
            $line->product = $p;
            $line->minQuantity = $min;
            $line->price = $price;
            $list->lines->add($line);
            $this->em->persist($line);
        }
        $this->em->flush();
        $resolver = static::getContainer()->get(PriceResolver::class);

        $this->assertSame(95.0, $resolver->resolve($p, null, 5.0)['price']);
        $this->assertSame(80.0, $resolver->resolve($p, null, 12.0)['price']);
        $this->assertSame('L1', $resolver->resolve($p, null, 12.0)['priceList']);
    }

    public function testVolumeAndStackablePromotions(): void
    {
        $c = $this->company();
        $p = $this->product($c);
        $mk = function (string $name, string $pct, string $minQty, bool $stackable) use ($c, $p) {
            $r = new \App\Entity\PriceRule();
            $r->company = $c;
            $r->name = $name;
            $r->product = $p;
            $r->discountPercent = $pct;
            $r->minQuantity = $minQty;
            $r->stackable = $stackable;
            $this->em->persist($r);
        };
        $mk('Promo 10', '10.00', '1.000', false);
        $mk('Promo 15 volume', '15.00', '10.000', false);
        $mk('Fidélité 5', '5.00', '1.000', true);
        $this->em->flush();
        $resolver = static::getContainer()->get(PriceResolver::class);

        $this->assertEqualsWithDelta(14.5, $resolver->resolve($p, null, 1.0)['discountPercent'], 0.001, '10 % puis 5 % cumulable');
        $this->assertEqualsWithDelta(19.25, $resolver->resolve($p, null, 10.0)['discountPercent'], 0.001, '15 % (volume) puis 5 %');
    }

    public function testBasketRuleThreshold(): void
    {
        $c = $this->company();
        $r = new \App\Entity\PriceRule();
        $r->company = $c;
        $r->kind = 'basket';
        $r->name = 'Panier 500';
        $r->minBasket = '500.00';
        $r->discountPercent = '5.00';
        $this->em->persist($r);
        $this->em->flush();
        $resolver = static::getContainer()->get(PriceResolver::class);
        $this->assertNull($resolver->basketRule($c, 499.0));
        $this->assertSame('Panier 500', $resolver->basketRule($c, 500.0)->name);
    }
}
