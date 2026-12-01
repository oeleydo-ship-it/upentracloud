<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Serves the OpenAPI 3.1 specification and interactive API reference at /docs/api.
 * OpenApiSpecTest keeps the paths and x-ability values in step with routes/api.php.
 */
class ApiDocsController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('docs/api', [
            'spec' => $this->buildSpec(),
            'baseUrl' => url('/api/v1'),
        ]);
    }

    public function spec(): JsonResponse
    {
        return response()->json($this->buildSpec());
    }

    /** @return array<string, mixed> */
    private function buildSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => config('app.name', 'Upentra Cloud').' API',
                'version' => '1.0.0',
                'description' => 'Manage servers, applications, deployments, databases, domains, and marketplace templates using Sanctum personal access tokens. '
                    .'Each token acts for one team and can never do more than your role on that team allows. '
                    .'Reads are limited to 120 requests a minute per token, writes and deploys to 10.',
            ],
            'servers' => [
                ['url' => url('/api/v1'), 'description' => 'API v1'],
            ],
            'components' => $this->components(),
            'security' => [['bearerAuth' => []]],
            'paths' => [
                '/me' => [
                    'get' => $this->operation('Who the token acts as', 'Account', 'read', [
                        '200' => ['description' => 'Your name and email, the token team, its abilities and expiry'],
                    ]),
                ],
                '/servers' => [
                    'get' => $this->listOperation('List servers', 'Servers', 'Team servers, newest first'),
                ],
                '/servers/{server}' => [
                    'get' => $this->operation('Get server details', 'Servers', 'read', [
                        '200' => ['description' => 'Server detail'],
                    ], ['server']),
                ],
                '/servers/{server}/reboot' => [
                    'post' => $this->operation('Reboot a server', 'Servers', 'write', [
                        '202' => ['description' => 'Reboot started'],
                        '422' => ['$ref' => '#/components/responses/ValidationFailed'],
                    ], ['server']),
                ],
                '/applications' => [
                    'get' => $this->listOperation('List applications', 'Applications', 'Team applications, newest first'),
                ],
                '/applications/{application}' => [
                    'get' => $this->operation('Get application details', 'Applications', 'read', [
                        '200' => ['description' => 'Application detail'],
                    ], ['application']),
                ],
                '/applications/{application}/deployments' => [
                    'get' => $this->listOperation('List application deployments', 'Deployments', 'Deployments, newest first', ['application']),
                ],
                '/applications/{application}/deploy' => [
                    'post' => $this->operation('Trigger a deployment', 'Deployments', 'deploy', [
                        '202' => ['description' => 'Deployment queued'],
                        '422' => ['$ref' => '#/components/responses/ValidationFailed'],
                    ], ['application']),
                ],
                '/applications/{application}/deployments/{deployment}/rollback' => [
                    'post' => $this->operation('Roll back to a previous release', 'Deployments', 'deploy', [
                        '202' => ['description' => 'Rollback queued'],
                        '422' => ['$ref' => '#/components/responses/ValidationFailed'],
                    ], ['application', 'deployment']),
                ],
                '/databases' => [
                    'get' => $this->listOperation('List team databases', 'Resources', 'Database instances by name'),
                ],
                '/domains' => [
                    'get' => $this->listOperation('List team domains', 'Resources', 'Domains and their certificate status, by hostname'),
                ],
                '/templates' => [
                    'get' => $this->listOperation('List active marketplace templates', 'Resources', 'Templates by name'),
                ],
            ],
        ];
    }

    /**
     * Every operation shares the auth, ability, rate limit and (with path params) not-found responses.
     *
     * @param  array<int|string, array<string, mixed>>  $responses  keyed by HTTP status
     * @param  list<string>  $pathParams
     * @param  list<array<string, mixed>>  $extraParams
     * @return array<string, mixed>
     */
    private function operation(string $summary, string $tag, string $ability, array $responses, array $pathParams = [], array $extraParams = []): array
    {
        $parameters = [
            ...array_map(fn (string $name): array => [
                'name' => $name,
                'in' => 'path',
                'required' => true,
                'description' => 'ULID of the '.$name,
                'schema' => ['type' => 'string'],
            ], $pathParams),
            ...$extraParams,
        ];

        $operation = [
            'summary' => $summary,
            'tags' => [$tag],
            'x-ability' => $ability,
            'description' => "Needs a token with the `{$ability}` ability.",
            'responses' => [
                ...$responses,
                '401' => ['$ref' => '#/components/responses/Unauthenticated'],
                '403' => ['$ref' => '#/components/responses/Forbidden'],
                ...($pathParams === [] ? [] : ['404' => ['$ref' => '#/components/responses/NotFound']]),
                '429' => ['$ref' => '#/components/responses/TooManyRequests'],
            ],
        ];

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        return $operation;
    }

    /**
     * @param  list<string>  $pathParams
     * @return array<string, mixed>
     */
    private function listOperation(string $summary, string $tag, string $description, array $pathParams = []): array
    {
        return $this->operation($summary, $tag, 'read', [
            '200' => [
                'description' => $description,
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'required' => ['data', 'meta'],
                    'properties' => [
                        'data' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'meta' => ['$ref' => '#/components/schemas/PaginationMeta'],
                    ],
                ]]],
            ],
        ], $pathParams, [
            ['$ref' => '#/components/parameters/Page'],
            ['$ref' => '#/components/parameters/PerPage'],
        ]);
    }

    /** @return array<string, mixed> */
    private function components(): array
    {
        $error = fn (string $description, string $schema = 'Error'): array => [
            'description' => $description,
            'content' => ['application/json' => ['schema' => ['$ref' => "#/components/schemas/{$schema}"]]],
        ];

        return [
            'securitySchemes' => [
                'bearerAuth' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'description' => 'Personal access token from Settings → API tokens, with read, write, or deploy abilities.',
                ],
            ],
            'parameters' => [
                'Page' => [
                    'name' => 'page',
                    'in' => 'query',
                    'description' => 'Page number, starting at 1.',
                    'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                ],
                'PerPage' => [
                    'name' => 'per_page',
                    'in' => 'query',
                    'description' => 'Items per page. Numbers outside 1–100 are clamped; anything else uses 25.',
                    'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                ],
            ],
            'schemas' => [
                'Error' => [
                    'type' => 'object',
                    'required' => ['message'],
                    'properties' => ['message' => ['type' => 'string']],
                ],
                'ValidationError' => [
                    'type' => 'object',
                    'required' => ['message', 'errors'],
                    'properties' => [
                        'message' => ['type' => 'string'],
                        'errors' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
                'PaginationMeta' => [
                    'type' => 'object',
                    'required' => ['currentPage', 'lastPage', 'perPage', 'total'],
                    'properties' => [
                        'currentPage' => ['type' => 'integer'],
                        'lastPage' => ['type' => 'integer'],
                        'perPage' => ['type' => 'integer'],
                        'total' => ['type' => 'integer'],
                    ],
                ],
            ],
            'responses' => [
                'Unauthenticated' => $error('Missing, invalid or expired token.'),
                'Forbidden' => $error('The token lacks the ability or is not valid for your team, your role does not allow it, or your IP is not on the team allowlist.'),
                'NotFound' => $error('No such record on the token team.'),
                'ValidationFailed' => $error('The request was understood but cannot be done right now.', 'ValidationError'),
                'TooManyRequests' => [
                    ...$error('Rate limit reached for this token.'),
                    'headers' => [
                        'Retry-After' => ['description' => 'Seconds until you can retry.', 'schema' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
    }
}
