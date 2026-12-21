<?php

namespace App\Service;

use App\Entity\Activity;
use App\Entity\CommercialDocument;
use App\Entity\Opportunity;
use App\Entity\Payment;
use App\Entity\ThirdParty;
use App\Entity\User;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class AccessService
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly CompanyContext $companyContext,
    ) {
    }

    public function isScopedToOwn(?User $user): bool
    {
        return $user !== null && $this->companyContext->getRole($user) === 'commercial';
    }

    private function companyId(?User $user): ?int
    {
        return $user ? $this->companyContext->getCompany($user)?->id : null;
    }

    public function canAccessThirdParty(?User $user, ?ThirdParty $thirdParty): bool
    {
        if (!$user || !$thirdParty) {
            return false;
        }
        if ($thirdParty->company?->id !== $this->companyId($user)) {
            return false;
        }
        if (!$this->isScopedToOwn($user)) {
            return true;
        }

        return $thirdParty->owner?->id === $user->id;
    }

    public function canAccessDocument(?User $user, ?CommercialDocument $document): bool
    {
        if (!$user || !$document) {
            return false;
        }
        if ($document->company?->id !== $this->companyId($user)) {
            return false;
        }
        if (!$this->isScopedToOwn($user)) {
            return true;
        }

        return $document->owner?->id === $user->id
            || $document->createdBy?->id === $user->id
            || $document->thirdParty?->owner?->id === $user->id;
    }

    public function canAccessOpportunity(?User $user, ?Opportunity $opportunity): bool
    {
        if (!$user || !$opportunity) {
            return false;
        }
        if ($opportunity->company?->id !== $this->companyId($user)) {
            return false;
        }

        return !$this->isScopedToOwn($user) || $opportunity->owner?->id === $user->id;
    }

    public function canAccessActivity(?User $user, ?Activity $activity): bool
    {
        if (!$user || !$activity) {
            return false;
        }
        if ($activity->company?->id !== $this->companyId($user)) {
            return false;
        }
        if (!$this->isScopedToOwn($user)) {
            return true;
        }

        return $activity->owner?->id === $user->id
            || $activity->thirdParty?->owner?->id === $user->id;
    }

    public function canAccessPayment(?User $user, ?Payment $payment): bool
    {
        if (!$user || !$payment) {
            return false;
        }
        if ($payment->company?->id !== $this->companyId($user)) {
            return false;
        }
        if (!$this->isScopedToOwn($user)) {
            return true;
        }

        return $payment->thirdParty?->owner?->id === $user->id;
    }

    public function assertThirdPartyAccess(?User $user, ?ThirdParty $thirdParty): void
    {
        if (!$this->canAccessThirdParty($user, $thirdParty)) {
            throw new AccessDeniedException('Vous n’avez pas accès à ce tiers.');
        }
    }

    public function assertDocumentAccess(?User $user, ?CommercialDocument $document): void
    {
        if (!$this->canAccessDocument($user, $document)) {
            throw new AccessDeniedException('Vous n’avez pas accès à ce document.');
        }
    }

    public function assertOpportunityAccess(?User $user, ?Opportunity $opportunity): void
    {
        if (!$this->canAccessOpportunity($user, $opportunity)) {
            throw new AccessDeniedException('Vous n’avez pas accès à cette opportunité.');
        }
    }

    public function assertActivityAccess(?User $user, ?Activity $activity): void
    {
        if (!$this->canAccessActivity($user, $activity)) {
            throw new AccessDeniedException('Vous n’avez pas accès à cette activité.');
        }
    }

    public function assertPaymentAccess(?User $user, ?Payment $payment): void
    {
        if (!$this->canAccessPayment($user, $payment)) {
            throw new AccessDeniedException('Vous n’avez pas accès à ce règlement.');
        }
    }
}
