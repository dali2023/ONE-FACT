<?php

namespace App\EventSubscriber;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Conflits d'accès concurrents au stock (verrou optimiste sur StockLevel / StockLot,
 * ou création simultanée de la même ligne de stock) : l'utilisateur est invité à
 * relancer l'opération au lieu de voir une erreur 500 ; l'API répond 409.
 */
class ConcurrencySubscriber implements EventSubscriberInterface
{
    public const MESSAGE = 'Le stock a été modifié simultanément par un autre utilisateur. Aucune donnée n\'a été perdue : veuillez relancer l\'opération.';

    public static function getSubscribedEvents(): array
    {
        return [ExceptionEvent::class => ['onKernelException', 10]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if (!self::isConcurrencyConflict($e)) {
            return;
        }
        $request = $event->getRequest();
        if (str_starts_with($request->getPathInfo(), '/api/')) {
            $event->setResponse(new JsonResponse(['error' => 'conflict', 'message' => self::MESSAGE], 409));

            return;
        }
        if ($request->hasSession() && ($session = $request->getSession()) instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', self::MESSAGE);
        }
        $target = $request->headers->get('referer') ?: '/';
        $event->setResponse(new RedirectResponse($target, 303));
    }

    public static function isConcurrencyConflict(\Throwable $e): bool
    {
        for ($i = 0; $e && $i < 5; $i++, $e = $e->getPrevious()) {
            if ($e instanceof OptimisticLockException) {
                return true;
            }
            if ($e instanceof UniqueConstraintViolationException
                && (str_contains($e->getMessage(), 'stock_level') || str_contains($e->getMessage(), 'stock_lot'))) {
                return true;
            }
        }

        return false;
    }
}
