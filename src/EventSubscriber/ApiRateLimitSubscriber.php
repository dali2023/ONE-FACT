<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Limitation de débit des appels API v1 (par jeton Bearer, ou par IP à défaut).
 * Répond 429 Too Many Requests avec Retry-After lorsque le quota est épuisé.
 */
class ApiRateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly RateLimiterFactory $apiLimiter)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 8],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api/v1')) {
            return;
        }

        // Hormis /me (utile pour diagnostiquer un jeton), la limitation s'applique aussi aux requêtes non authentifiées.
        $authorization = (string) $request->headers->get('Authorization', '');
        $key = $authorization !== ''
            ? 'token:'.hash('sha256', $authorization)
            : 'ip:'.($request->getClientIp() ?? 'unknown');

        $limiter = $this->apiLimiter->create($key);
        $consume = $limiter->consume(1);

        if (!$consume->isAccepted()) {
            $retryAfter = max(1, $consume->getRetryAfter()->getTimestamp() - time());
            $event->setResponse(new JsonResponse([
                'error' => 'rate_limited',
                'message' => 'Trop de requêtes API. Veuillez réessayer plus tard.',
            ], 429, [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $consume->getLimit(),
                'X-RateLimit-Remaining' => (string) $consume->getRemainingTokens(),
            ]));
        }
    }
}
