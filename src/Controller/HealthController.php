<?php

namespace App\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class HealthController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/healthz', name: 'app_healthz', methods: ['GET'])]
    public function healthz(): JsonResponse
    {
        $db = false;
        try {
            $this->em->getConnection()->executeQuery('SELECT 1')->fetchOne();
            $db = true;
        } catch (\Throwable) {
            $db = false;
        }

        return new JsonResponse([
            'status' => $db ? 'ok' : 'degraded',
            'app' => 'ONE FACT',
            'time' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'checks' => ['database' => $db ? 'ok' : 'error'],
        ], $db ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
