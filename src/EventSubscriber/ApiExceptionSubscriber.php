<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug = false,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ExceptionEvent::class => 'onKernelException'];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api/v1')) {
            return;
        }
        $throwable = $event->getThrowable();

        if ($throwable instanceof AccessDeniedException || $throwable instanceof AccessDeniedHttpException) {
            $status = 403;
            $error = 'forbidden';
            $message = 'Accès refusé : permission insuffisante ou périmètre non autorisé.';
        } elseif ($throwable instanceof NotFoundHttpException) {
            $status = 404;
            $error = 'not_found';
            $message = $throwable->getMessage() ?: 'Ressource introuvable.';
        } elseif ($throwable instanceof \DomainException) {
            $status = 422;
            $error = 'validation_error';
            $message = $throwable->getMessage();
        } elseif ($throwable instanceof HttpExceptionInterface) {
            $status = $throwable->getStatusCode();
            $error = match ($status) {
                400 => 'bad_request',
                401 => 'unauthorized',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                default => 'http_error',
            };
            $message = $throwable->getMessage() ?: 'Erreur HTTP.';
        } else {
            $status = 500;
            $error = 'server_error';
            $message = 'Erreur interne du serveur.';
            if ($this->debug) {
                $message = $throwable->getMessage();
            }
        }

        $headers = $throwable instanceof HttpExceptionInterface ? $throwable->getHeaders() : [];
        $event->setResponse(new JsonResponse([
            'error' => $error,
            'message' => $message,
        ], $status, $headers));
        $event->stopPropagation();
    }
}
