<?php

namespace App\Service;

use Symfony\Component\Routing\RouterInterface;

/**
 * Génère dynamiquement la spécification OpenAPI 3.0 de l'API v1 à partir des routes
 * déclarées (préfixe /api/v1), complétée par les schémas métier principaux.
 */
class OpenApiService
{
    public function __construct(private readonly RouterInterface $router)
    {
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $paths = [];
        $tags = [];
        foreach ($this->router->getRouteCollection() as $name => $route) {
            $path = $route->getPath();
            if (!str_starts_with($path, '/api/v1') || str_starts_with($path, '/api/v1/openapi')) {
                continue;
            }
            $methods = array_values(array_filter($route->getMethods() ?: ['GET'], fn (string $m) => $m !== 'HEAD'));
            if ($methods === []) {
                continue;
            }
            $relative = substr($path, strlen('/api/v1')) ?: '/';
            $segments = explode('/', trim($relative, '/'));
            $tag = match (true) {
                str_starts_with($relative, '/documents') => 'Documents',
                str_starts_with($relative, '/third-parties') => 'Tiers',
                str_starts_with($relative, '/products') || str_starts_with($relative, '/variants') => 'Catalogue',
                str_starts_with($relative, '/stock') || str_starts_with($relative, '/lots') => 'Stock',
                str_starts_with($relative, '/payments') || str_starts_with($relative, '/bank') => 'Règlements',
                str_starts_with($relative, '/webhooks') => 'Webhooks',
                str_starts_with($relative, '/me') => 'Authentification',
                default => 'Général',
            };
            $tags[$tag] = ['name' => $tag];
            $operationId = $route->getDefault('_route') ?: $name;
            foreach ($methods as $method) {
                $operation = [
                    'operationId' => $operationId,
                    'tags' => [$tag],
                    'summary' => $this->summary($name, $relative, $method),
                    'parameters' => $this->parameters($relative, $method),
                    'security' => [['bearerAuth' => []]],
                    'responses' => [
                        '200' => ['description' => 'Succès', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                        '201' => ['description' => 'Créé'],
                        '204' => ['description' => 'Sans contenu'],
                        '400' => ['description' => 'Requête invalide', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                        '401' => ['description' => 'Non authentifié'],
                        '403' => ['description' => 'Accès refusé'],
                        '404' => ['description' => 'Introuvable'],
                        '409' => ['description' => 'Conflit / idempotence'],
                        '422' => ['description' => 'Règle métier non respectée', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                        '429' => ['description' => 'Trop de requêtes'],
                    ],
                ];
                if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                    $operation['requestBody'] = [
                        'required' => true,
                        'content' => [
                            'application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]],
                            'text/csv' => ['schema' => ['type' => 'string']],
                        ],
                    ];
                    $operation['responses'] = [
                        '201' => $operation['responses']['201'],
                        '200' => $operation['responses']['200'],
                    ] + $operation['responses'];
                }
                if ($method === 'DELETE') {
                    $operation['responses'] = ['204' => $operation['responses']['204']] + $operation['responses'];
                }
                $paths[$relative][strtolower($method)] = $operation;
            }
        }
        ksort($paths);
        ksort($tags);

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'ONE FACT API',
                'version' => '1.0.0',
                'description' => "API REST multi-société de la plateforme ONE FACT.\n\n"
                    ."- Authentification : en-tête `Authorization: Bearer <jeton>`.\n"
                    ."- Société active : en-tête `X-Company-Id` ou paramètre `company_id` (adhésion requise).\n"
                    ."- Idempotence : en-tête `Idempotency-Key` sur les créations.\n"
                    ."- Limitation de débit : en-têtes `X-RateLimit-*`.\n"
                    .'- Webhooks signés : `X-OneFact-Signature: sha256=…` (HMAC SHA-256).',
            ],
            'servers' => [['url' => '/api/v1', 'description' => 'API v1 (chemins relatifs au préfixe /api/v1)']],
            'tags' => array_values($tags),
            'paths' => $paths === [] ? new \stdClass() : $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'API token'],
                ],
                'schemas' => [
                    'Error' => [
                        'type' => 'object',
                        'properties' => [
                            'error' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                            'details' => ['type' => 'object', 'additionalProperties' => true],
                        ],
                    ],
                    'Company' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'code' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'currency' => ['type' => 'string'],
                            'locale' => ['type' => 'string', 'enum' => ['fr', 'en', 'ar']],
                        ],
                    ],
                    'ThirdParty' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'code' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'type' => ['type' => 'string', 'enum' => ['customer', 'prospect', 'supplier']],
                            'email' => ['type' => 'string', 'format' => 'email', 'nullable' => true],
                            'status' => ['type' => 'string'],
                        ],
                    ],
                    'Product' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'sku' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'type' => ['type' => 'string'],
                            'sale_price' => ['type' => 'number'],
                            'purchase_cost' => ['type' => 'number'],
                            'valuation_method' => ['type' => 'string', 'enum' => ['standard', 'fifo', 'cump']],
                            'tracking' => ['type' => 'string', 'enum' => ['none', 'lot', 'serial']],
                            'has_variants' => ['type' => 'boolean'],
                            'variants' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ProductVariant']],
                        ],
                    ],
                    'ProductVariant' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'sku' => ['type' => 'string'],
                            'name' => ['type' => 'string', 'nullable' => true],
                            'attributes' => ['type' => 'object', 'additionalProperties' => true],
                            'sale_price' => ['type' => 'number', 'nullable' => true],
                            'purchase_cost' => ['type' => 'number', 'nullable' => true],
                        ],
                    ],
                    'DocumentLine' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'nullable' => true],
                            'variant_id' => ['type' => 'integer', 'nullable' => true],
                            'designation' => ['type' => 'string'],
                            'quantity' => ['type' => 'number'],
                            'unit_price' => ['type' => 'number'],
                            'discount_percent' => ['type' => 'number'],
                            'tax_rate' => ['type' => 'number'],
                            'lot_number' => ['type' => 'string', 'nullable' => true],
                            'expiry_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                        ],
                    ],
                    'Document' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'type' => ['type' => 'string', 'enum' => ['quote', 'order', 'delivery', 'invoice', 'credit_note', 'purchase_order', 'receipt']],
                            'number' => ['type' => 'string'],
                            'status' => ['type' => 'string'],
                            'third_party_id' => ['type' => 'integer'],
                            'issue_date' => ['type' => 'string', 'format' => 'date'],
                            'due_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                            'currency' => ['type' => 'string'],
                            'total' => ['type' => 'number'],
                            'lines' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/DocumentLine']],
                        ],
                    ],
                    'Payment' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'number' => ['type' => 'string'],
                            'status' => ['type' => 'string', 'enum' => ['posted', 'cancelled', 'refunded']],
                            'method' => ['type' => 'string'],
                            'date' => ['type' => 'string', 'format' => 'date'],
                            'amount' => ['type' => 'number'],
                            'refunded_amount' => ['type' => 'number'],
                            'net_amount' => ['type' => 'number'],
                            'unallocated_amount' => ['type' => 'number'],
                            'reconciled' => ['type' => 'boolean'],
                            'bank_reference' => ['type' => 'string', 'nullable' => true],
                            'third_party_id' => ['type' => 'integer'],
                            'allocations' => ['type' => 'array', 'items' => ['type' => 'object']],
                        ],
                    ],
                    'StockLot' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'lot_number' => ['type' => 'string'],
                            'product_id' => ['type' => 'integer'],
                            'variant_id' => ['type' => 'integer', 'nullable' => true],
                            'warehouse_id' => ['type' => 'integer'],
                            'quantity' => ['type' => 'number'],
                            'initial_quantity' => ['type' => 'number'],
                            'unit_cost' => ['type' => 'number'],
                            'expiry_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                        ],
                    ],
                    'WebhookEndpoint' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string', 'nullable' => true],
                            'url' => ['type' => 'string', 'format' => 'uri'],
                            'secret' => ['type' => 'string', 'nullable' => true],
                            'events' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'active' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /** @return list<array<string, mixed>> */
    private function parameters(string $relative, string $method): array
    {
        $params = [];
        if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $relative, $matches)) {
            foreach ($matches[1] as $name) {
                $params[] = [
                    'name' => $name,
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => str_ends_with($name, 'id') ? 'integer' : 'string'],
                ];
            }
        }
        if (in_array($method, ['GET', 'DELETE'], true)) {
            $params[] = ['name' => 'company_id', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer'], 'description' => 'Société active (sinon X-Company-Id)'];
        }
        if ($method === 'POST') {
            $params[] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Clé d’idempotence'];
        }
        $params[] = ['name' => 'X-Company-Id', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'integer'], 'description' => 'Société active'];

        return $params;
    }

    private function summary(string $name, string $relative, string $method): string
    {
        $labels = [
            'GET' => 'Consulter',
            'POST' => 'Créer / exécuter',
            'PUT' => 'Remplacer',
            'PATCH' => 'Modifier',
            'DELETE' => 'Supprimer',
        ];
        $action = preg_match('#/(validate|confirm|accept|refuse|cancel|transform|convert|send|cancel-payment|refund|reconcile|reconcile-payment|retry|test)$#', $relative, $m)
            ? $m[1]
            : (str_ends_with($relative, 's') && $method === 'GET' ? 'Lister' : ($labels[$method] ?? $method));

        return $action.' '.$relative;
    }
}
