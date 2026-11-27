<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Serves the OpenAPI 3.1 specification and interactive API reference at /docs/api. */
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
                'description' => 'Manage servers, applications, deployments, databases, domains, and marketplace templates using Sanctum personal access tokens.',
            ],
            'servers' => [
                ['url' => url('/api/v1'), 'description' => 'API v1'],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Sanctum Personal Access Token with read, write, or deploy abilities.',
                    ],
                ],
            ],
            'security' => [['bearerAuth' => []]],
            'paths' => [
                '/servers' => [
                    'get' => [
                        'summary' => 'List servers',
                        'tags' => ['Servers'],
                        'x-ability' => 'read',
                        'responses' => ['200' => ['description' => 'Paginated list of team servers']],
                    ],
                ],
                '/servers/{server}' => [
                    'get' => [
                        'summary' => 'Get server details',
                        'tags' => ['Servers'],
                        'x-ability' => 'read',
                        'parameters' => [['name' => 'server', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => ['description' => 'Server detail']],
                    ],
                ],
                '/servers/{server}/reboot' => [
                    'post' => [
                        'summary' => 'Reboot a server',
                        'tags' => ['Servers'],
                        'x-ability' => 'write',
                        'parameters' => [['name' => 'server', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => ['202' => ['description' => 'Reboot queued']],
                    ],
                ],
                '/applications' => [
                    'get' => [
                        'summary' => 'List applications',
                        'tags' => ['Applications'],
                        'x-ability' => 'read',
                        'responses' => ['200' => ['description' => 'Paginated list of team applications']],
                    ],
                ],
                '/applications/{application}' => [
                    'get' => [
                        'summary' => 'Get application details',
                        'tags' => ['Applications'],
                        'x-ability' => 'read',
                        'parameters' => [['name' => 'application', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => ['description' => 'Application detail']],
                    ],
                ],
                '/applications/{application}/deployments' => [
                    'get' => [
                        'summary' => 'List application deployments',
                        'tags' => ['Deployments'],
                        'x-ability' => 'read',
                        'parameters' => [['name' => 'application', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => ['description' => 'Last 20 deployments']],
                    ],
                ],
                '/applications/{application}/deploy' => [
                    'post' => [
                        'summary' => 'Trigger a deployment',
                        'tags' => ['Deployments'],
                        'x-ability' => 'deploy',
                        'parameters' => [['name' => 'application', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => ['202' => ['description' => 'Deployment queued']],
                    ],
                ],
                '/applications/{application}/deployments/{deployment}/rollback' => [
                    'post' => [
                        'summary' => 'Rollback to a previous release',
                        'tags' => ['Deployments'],
                        'x-ability' => 'deploy',
                        'parameters' => [
                            ['name' => 'application', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                            ['name' => 'deployment', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => ['202' => ['description' => 'Rollback queued']],
                    ],
                ],
                '/databases' => [
                    'get' => [
                        'summary' => 'List team databases',
                        'tags' => ['Resources'],
                        'x-ability' => 'read',
                        'responses' => ['200' => ['description' => 'List of database instances']],
                    ],
                ],
                '/domains' => [
                    'get' => [
                        'summary' => 'List team domains',
                        'tags' => ['Resources'],
                        'x-ability' => 'read',
                        'responses' => ['200' => ['description' => 'List of domains and SSL status']],
                    ],
                ],
                '/templates' => [
                    'get' => [
                        'summary' => 'List active marketplace templates',
                        'tags' => ['Resources'],
                        'x-ability' => 'read',
                        'responses' => ['200' => ['description' => 'List of templates']],
                    ],
                ],
            ],
        ];
    }
}
