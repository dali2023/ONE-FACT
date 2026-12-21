<?php

namespace App\Tests\Service;

use App\EventSubscriber\ConcurrencySubscriber;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\TestCase;

class ConcurrencySubscriberTest extends TestCase
{
    public function testOptimisticLockIsRecognisedEvenWhenWrapped(): void
    {
        $e = new \RuntimeException('wrap', 0, OptimisticLockException::lockFailed(new \stdClass()));
        $this->assertTrue(ConcurrencySubscriber::isConcurrencyConflict($e));
    }

    public function testOtherErrorsAreIgnored(): void
    {
        $this->assertFalse(ConcurrencySubscriber::isConcurrencyConflict(new \DomainException('Stock insuffisant')));
    }
}
