<?php

namespace App\Tests;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\Warehouse;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Base : schéma SQLite recréé à vide avant chaque test (base var/test.db), fabriques d'entités. */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $meta = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);
    }

    protected function tearDown(): void
    {
        $this->em->close();
        parent::tearDown();
    }

    protected function company(): Company
    {
        $c = new Company();
        $c->name = 'Société test';
        $c->code = 'T'.random_int(1000, 9999);
        $this->em->persist($c);

        return $c;
    }

    protected function warehouse(Company $c, string $code = 'D1'): Warehouse
    {
        $w = new Warehouse();
        $w->company = $c;
        $w->code = $code;
        $w->name = 'Dépôt '.$code;
        $this->em->persist($w);

        return $w;
    }

    protected function product(Company $c, string $sku = 'P1', string $price = '100.000'): Product
    {
        $p = new Product();
        $p->company = $c;
        $p->sku = $sku;
        $p->name = 'Article '.$sku;
        $p->salePrice = $price;
        $p->purchaseCost = '60.000';
        $this->em->persist($p);

        return $p;
    }

    protected function customer(Company $c, string $code = 'C1'): ThirdParty
    {
        $t = new ThirdParty();
        $t->company = $c;
        $t->code = $code;
        $t->name = 'Client '.$code;
        $this->em->persist($t);

        return $t;
    }
}
