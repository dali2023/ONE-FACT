<?php

namespace App\EventSubscriber;

use App\Service\CompanyContext;
use App\Service\TranslatorService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Détermine la langue de la requête (paramètre ?lang=, session web, préférence utilisateur, langue société).
 */
class LocaleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TranslatorService $translator,
        private readonly CompanyContext $companyContext,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Après le firewall (8) pour disposer de l'utilisateur authentifié.
            KernelEvents::REQUEST => [['onKernelRequest', 4]],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $lang = $request->query->get('lang');
        if (is_string($lang) && isset(TranslatorService::LOCALES[$lang])) {
            if (!$request->isXmlHttpRequest() && $request->hasSession() && !str_starts_with($request->getPathInfo(), '/api/')) {
                // Mémorise le choix explicite pour la suite de la navigation.
                $request->getSession()->set('_locale', $lang);
            }
        }
        $user = $this->companyContext->getUser();
        $locale = $this->translator->resolveLocaleFromRequest($user);
        $this->translator->setLocale($locale);
        $request->attributes->set('_locale', $locale);
        $request->setLocale($locale);
    }
}
