<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

/** @return Collection<int, Route> */
function v1Routes()
{
    return collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => str_starts_with((string) $route->getName(), 'api.v1.'))
        ->values();
}

function v1SpecPath(Route $route): string
{
    return Str::after('/'.$route->uri(), '/api/v1');
}

/** The token ability a route needs, read from its "ability:x" middleware. */
function v1RouteAbility(Route $route): ?string
{
    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && str_starts_with($middleware, 'ability:')) {
            return Str::after($middleware, 'ability:');
        }
    }

    return null;
}

test('spec documents every v1 route with its ability', function () {
    $paths = $this->getJson('/docs/api.json')->assertOk()->json('paths');

    foreach (v1Routes() as $route) {
        $method = strtolower($route->methods()[0]);
        $path = v1SpecPath($route);

        expect($paths)->toHaveKey($path)
            ->and($paths[$path])->toHaveKey($method)
            ->and($paths[$path][$method]['x-ability'] ?? null)
            ->toBe(v1RouteAbility($route), "{$method} {$path}");
    }
});

test('spec has no operations without a route', function () {
    $paths = $this->getJson('/docs/api.json')->json('paths');
    $routed = v1Routes()->map(fn (Route $r) => strtolower($r->methods()[0]).' '.v1SpecPath($r))->all();

    foreach ($paths as $path => $operations) {
        foreach (array_keys($operations) as $method) {
            expect($routed)->toContain("{$method} {$path}");
        }
    }
});

test('spec lists are documented as paginated', function () {
    $paths = $this->getJson('/docs/api.json')->json('paths');

    $lists = ['/servers', '/applications', '/applications/{application}/deployments', '/databases', '/domains', '/templates'];

    foreach ($lists as $path) {
        $names = collect($paths[$path]['get']['parameters'] ?? [])
            ->map(fn (array $p) => $p['$ref'] ?? $p['name'])
            ->all();

        expect($names)->toContain('#/components/parameters/PerPage')
            ->toContain('#/components/parameters/Page');
    }
});

test('every operation documents the shared error responses', function () {
    $spec = $this->getJson('/docs/api.json')->json();

    expect($spec['components']['schemas'])->toHaveKeys(['Error', 'ValidationError', 'PaginationMeta']);

    foreach ($spec['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            expect($operation['responses'])->toHaveKeys(['401', '403', '429'], "{$method} {$path}");

            if (str_contains($path, '{')) {
                expect($operation['responses'])->toHaveKeys(['404'], "{$method} {$path}");
            }
        }
    }
});
