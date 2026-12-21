<?php

namespace App\Tests\Service;

use App\Entity\AsyncJob;
use App\Service\JobQueue;
use App\Service\SensitiveDataMasker;
use App\Tests\DatabaseTestCase;

class PlatformTest extends DatabaseTestCase
{
    public function testMasking(): void
    {
        $m = new SensitiveDataMasker();
        $r = $m->maskArray(['password' => 'hunter2', 'api_token' => 'abc', 'iban' => 'FR7630006000011234567890189', 'note' => 'Carte 4111 1111 1111 1111 et IBAN FR76 3000 6000 0112 3456 7890 189, Bearer abcdef123456', 'nested' => ['secret' => 'x', 'amount' => 12]]);
        $this->assertSame('***', $r['password']);
        $this->assertSame('***', $r['api_token']);
        $this->assertSame('FR76*******************0189', $r['iban']);
        $this->assertStringNotContainsString('4111 1111 1111 1111', $r['note']);
        $this->assertStringContainsString('1111', $r['note']);
        $this->assertStringNotContainsString('3456 7890', $r['note']);
        $this->assertStringContainsString('Bearer ***', $r['note']);
        $this->assertSame('***', $r['nested']['secret']);
        $this->assertSame(12, $r['nested']['amount']);
        $this->assertSame('Facture 2026-0042 de 1234.50', $m->maskString('Facture 2026-0042 de 1234.50'));
    }

    public function testQueueRetriesThenFails(): void
    {
        $q = self::getContainer()->get(JobQueue::class);
        $job = $q->enqueue('inconnu', []);
        $now = new \DateTimeImmutable('+1 minute');
        [$n, $ok, $ko] = $q->work(10, $now);
        $this->assertSame([1, 0, 0], [$n, $ok, $ko]);
        $this->assertSame('pending', $job->status);
        $this->assertGreaterThan($now, $job->availableAt);
        $job->maxAttempts = 2;
        $this->em->flush();
        [, , $ko] = $q->work(10, new \DateTimeImmutable('+1 day'));
        $this->assertSame(1, $ko);
        $this->assertSame('failed', $job->status);
        $this->assertCount(1, $this->em->getRepository(AsyncJob::class)->findAll());
    }
}
