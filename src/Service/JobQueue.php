<?php

namespace App\Service;

use App\Entity\AsyncJob;
use App\Entity\WebhookDelivery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/** File de tâches en base : enqueue / traitement avec reprises (délai 1, 5, 25… minutes). */
class JobQueue
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[AutowireLocator(['webhooks' => WebhookService::class])]
        private readonly ContainerInterface $services,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function enqueue(string $type, array $payload, ?\DateTimeImmutable $at = null): AsyncJob
    {
        $job = new AsyncJob();
        $job->type = $type;
        $job->payload = $payload;
        if ($at) {
            $job->availableAt = $at;
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** Traite au plus $limit tâches échues ; retourne [traitées, réussies, en échec définitif]. @return array{int,int,int} */
    public function work(int $limit = 50, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $jobs = $this->em->createQueryBuilder()->select('j')->from(AsyncJob::class, 'j')
            ->andWhere('j.status = :s')->andWhere('j.availableAt <= :now')
            ->setParameter('s', 'pending')->setParameter('now', $now)
            ->orderBy('j.id', 'ASC')->setMaxResults($limit)->getQuery()->getResult();
        $done = $failed = 0;
        foreach ($jobs as $job) {
            $job->status = 'running';
            ++$job->attempts;
            $this->em->flush();
            try {
                $this->handle($job);
                $job->status = 'done';
                $job->finishedAt = new \DateTimeImmutable();
                $job->lastError = null;
                ++$done;
            } catch (\Throwable $e) {
                $job->lastError = mb_substr((new SensitiveDataMasker())->maskString($e->getMessage()), 0, 500);
                if ($job->attempts >= $job->maxAttempts) {
                    $job->status = 'failed';
                    $job->finishedAt = new \DateTimeImmutable();
                    ++$failed;
                } else {
                    $job->status = 'pending';
                    $job->availableAt = $now->modify('+'.(5 ** ($job->attempts - 1)).' minutes');
                }
            }
            $this->em->flush();
        }

        return [count($jobs), $done, $failed];
    }

    private function handle(AsyncJob $job): void
    {
        switch ($job->type) {
            case 'webhook':
                $d = $this->em->getRepository(WebhookDelivery::class)->find((int) ($job->payload['delivery_id'] ?? 0));
                if (!$d) {
                    return; // remise supprimée : rien à faire
                }
                $d->attempts = max($d->attempts, $job->attempts);
                $res = $this->services->get('webhooks')->deliver($d);
                if ($res->status !== 'delivered') {
                    throw new \RuntimeException($res->error ?: 'HTTP '.$res->responseCode);
                }
                break;
            default:
                throw new \RuntimeException('Type de tâche inconnu : '.$job->type);
        }
    }
}
