<?php

namespace App\Controller;

use App\Service\OpenApiService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Spécification OpenAPI 3.0 dynamique de l'API v1 (accès public, sans jeton).
 */
#[Route('/api/v1')]
class OpenApiController
{
    public function __construct(private readonly OpenApiService $openApi)
    {
    }

    #[Route('/openapi.json', name: 'api_openapi', methods: ['GET'])]
    public function json(): JsonResponse
    {
        $response = new JsonResponse($this->openApi->build());
        $response->headers->set('Cache-Control', 'public, max-age=300');
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }
}
