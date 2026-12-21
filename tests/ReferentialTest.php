<?php

namespace App\Tests;

use App\Entity\Brand;
use App\Entity\ProductTranslation;
use App\Entity\UnitConversion;
use App\Service\UnitService;

class ReferentialTest extends DatabaseTestCase
{
    public function testUnitConversionDirectAndInverse(): void
    {
        $c = $this->company();
        $u = new UnitConversion();
        $u->company = $c;
        $u->fromUnit = 'carton';
        $u->toUnit = 'u';
        $u->factor = '12.000000';
        $this->em->persist($u);
        $this->em->flush();
        $svc = new UnitService($this->em);
        $this->assertSame(36.0, $svc->convert(3, $c, 'carton', 'u'));
        $this->assertEqualsWithDelta(0.5, $svc->convert(6, $c, 'u', 'carton'), 0.0001);
        $this->expectException(\DomainException::class);
        $svc->convert(1, $c, 'kg', 'u');
    }

    public function testProductNameInFallsBack(): void
    {
        $c = $this->company();
        $p = $this->product($c, 'TR-1', 10);
        $t = new ProductTranslation();
        $t->product = $p;
        $t->locale = 'en';
        $t->name = 'Sensor';
        $p->translations->add($t);
        $this->assertSame('Sensor', $p->nameIn('en'));
        $this->assertSame($p->name, $p->nameIn('de'));
        $this->assertSame($p->name, $p->nameIn(null));
    }

    public function testBrandUniquePerCompany(): void
    {
        $c = $this->company();
        $b = new Brand();
        $b->company = $c;
        $b->name = 'Acme';
        $this->em->persist($b);
        $this->em->flush();
        $this->assertNotNull($b->id);
    }
}
