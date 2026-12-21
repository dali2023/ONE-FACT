<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\AuditService;
use App\Service\CompanyContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

class LoginSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditService $audit,
        private readonly CompanyContext $companyContext,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LoginFailureEvent::class => 'onLoginFailure',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }
        $user->lastLoginAt = new \DateTimeImmutable();
        $this->em->flush();
        $company = $this->companyContext->getCompany($user) ?? $user->company;
        $this->audit->log('login', 'user', $user->id, 'Connexion réussie : '.$user->email, [], $user, $company);
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $identifier = 'inconnu';
        $passport = $event->getPassport();
        if ($passport && $passport->hasBadge(UserBadge::class)) {
            $identifier = $passport->getBadge(UserBadge::class)->getUserIdentifier();
        }
        $this->audit->log('login_failed', 'user', null, 'Échec de connexion : '.$identifier, ['identifier' => $identifier]);
    }
}
