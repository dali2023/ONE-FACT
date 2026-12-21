<?php

namespace App\Tests\Service;

use App\Entity\StockLevel;
use App\Service\StockService;
use App\Tests\DatabaseTestCase;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\OptimisticLockException;

/**
 * Deux « utilisateurs » (deux EntityManager sur la même base) lisent le même niveau de stock
 * puis tentent chacun de le modifier : le second flush doit être rejeté (verrou optimiste)
 * au lieu d'écraser silencieusement la sortie du premier (« lost update »).
 */
class StockConcurrencyTest extends DatabaseTestCase
{
    public function testSecondConcurrentWriteIsRejectedAndNothingIsLost(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();
        $stock = static::getContainer()->get(StockService::class);
        $stock->move($p, $w, 10, 'entry', 'T-0', null, null, $c);
        $this->em->flush();
        $levelId = $stock->getLevel($p, $w)->id;

        // Second gestionnaire d'entités indépendant (connexion distincte, même fichier SQLite).
        $em2 = new EntityManager(
            \Doctrine\DBAL\DriverManager::getConnection($this->em->getConnection()->getParams()),
            $this->em->getConfiguration(),
        );
        $levelB = $em2->find(StockLevel::class, $levelId);
        $this->assertSame(10.0, $levelB->getQuantityFloat());

        // A sort 8 unités et valide.
        $stock->move($p, $w, -8, 'exit', 'T-A', null, null, $c);
        $this->em->flush();

        // B, avec sa lecture périmée (10), tente de sortir 8 unités.
        $levelB->quantity = number_format($levelB->getQuantityFloat() - 8, 3, '.', '');
        $this->expectException(OptimisticLockException::class);
        try {
            $em2->flush();
        } finally {
            $this->em->clear();
            $this->assertSame(2.0, $stock->getPhysical($this->em->find(\App\Entity\Product::class, $p->id), $this->em->find(\App\Entity\Warehouse::class, $w->id)));
        }
    }

    public function testVersionIncrementsOnEachMovement(): void
    {
        $c = $this->company();
        $w = $this->warehouse($c);
        $p = $this->product($c);
        $this->em->flush();
        $stock = static::getContainer()->get(StockService::class);
        $stock->move($p, $w, 5, 'entry', 'T-1', null, null, $c);
        $this->em->flush();
        $v1 = $stock->getLevel($p, $w)->version;
        $stock->move($p, $w, -1, 'exit', 'T-2', null, null, $c);
        $this->em->flush();

        $this->assertSame($v1 + 1, $stock->getLevel($p, $w)->version);
    }
}
