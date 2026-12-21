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
}
