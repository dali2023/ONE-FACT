<?php

namespace App\Service;

use App\Entity\AuditLog;
use App\Entity\Company;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class AuditService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly CompanyContext $companyContext,
        private readonly SensitiveDataMasker $masker,
    ) {
    }

    public function log(
        string $action,
        string $entityType,
        ?int $entityId,
        string $summary,
        array $details = [],
        ?User $user = null,
        ?Company $company = null,
    ): AuditLog {
        $log = new AuditLog();
        $user ??= $this->security->getUser();
        if ($user instanceof User) {
            $log->user = $user;
            $company ??= $this->companyContext->getCompany($user) ?? $user->company;
        }
        $log->company = $company;
        $log->action = $action;
        $log->entityType = $entityType;
        $log->entityId = $entityId;
        $log->summary = mb_substr($this->masker->maskString($summary), 0, 255);
        $log->details = $details ? $this->masker->maskArray($details) : null;
        $request = $this->requestStack->getCurrentRequest();
        $log->ip = $request?->getClientIp();

        $prev = $this->em->createQueryBuilder()->select('l.hash')->from(AuditLog::class, 'l')
            ->andWhere($company ? 'l.company = :c' : 'l.company IS NULL')->andWhere('l.hash IS NOT NULL')
            ->orderBy('l.id', 'DESC')->setMaxResults(1);
        if ($company) {
            $prev->setParameter('c', $company);
        }
        $prevHash = (string) ($prev->getQuery()->getOneOrNullResult()['hash'] ?? '');
        $log->hash = self::computeHash($prevHash, $log);
        $this->em->persist($log);
        $this->em->flush();

        return $log;
    }

    public static function computeHash(string $prevHash, AuditLog $l): string
    {
        return hash('sha256', json_encode([$prevHash, $l->action, $l->entityType, $l->entityId, $l->summary, $l->details, $l->ip, $l->createdAt->format('Y-m-d H:i:s')], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /** Recalcule la chaîne d'une société ; retourne l'id de la première entrée altérée (ou null si intègre) et le nombre d'entrées chaînées. @return array{?int, int} */
    public function verify(?Company $company): array
    {
        $qb = $this->em->createQueryBuilder()->select('l')->from(AuditLog::class, 'l')->andWhere('l.hash IS NOT NULL')
            ->andWhere($company ? 'l.company = :c' : 'l.company IS NULL')->orderBy('l.id', 'ASC');
        if ($company) {
            $qb->setParameter('c', $company);
        }
        $prev = '';
        $n = 0;
        foreach ($qb->getQuery()->toIterable() as $l) {
            if (!hash_equals(self::computeHash($prev, $l), (string) $l->hash)) {
                return [$l->id, $n];
            }
            $prev = (string) $l->hash;
            ++$n;
            $this->em->detach($l);
        }

        return [null, $n];
    }
}
