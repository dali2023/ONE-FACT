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

        $this->em->persist($log);
        $this->em->flush();

        return $log;
    }
}
