<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;

/** @return array{User, Server, Application} */
function paginationFixture(): array
{
    $user = User::factory()->withPersonalTeam()->create();
    $teamId = $user->currentTeam->id;
    $server = Server::factory()->create(['team_id' => $teamId, 'status' => ServerStatus::Ready]);
    $app = Application::factory()->create(['team_id' => $teamId, 'server_id' => $server->id]);

    return [$user, $server, $app];
}

test('lists clamp per_page', function (string $given, int $expected) {
    [$user] = paginationFixture();

    $this->withToken(apiToken($user))
        ->getJson('/api/v1/domains?per_page='.$given)
        ->assertOk()
        ->assertJsonPath('meta.perPage', $expected);
})->with([
    'zero' => ['0', 1],
    'too large' => ['1000', 100],
    'not a number' => ['abc', 25],
    'empty' => ['', 25],
    'negative' => ['-5', 1],
    'array' => ['[]', 25],
]);

test('non-numeric page falls back to the first page', function () {
    [$user] = paginationFixture();

    $this->withToken(apiToken($user))
        ->getJson('/api/v1/servers?page=abc')
        ->assertOk()
        ->assertJsonPath('meta.currentPage', 1);
});

test('every v1 list returns data and meta', function () {
    [$user, , $app] = paginationFixture();
    $plain = apiToken($user);

    $lists = [
        '/api/v1/servers',
        '/api/v1/applications',
        "/api/v1/applications/{$app->ulid}/deployments",
        '/api/v1/databases',
        '/api/v1/domains',
        '/api/v1/templates',
    ];

    foreach ($lists as $uri) {
        $this->withToken($plain)->getJson($uri)
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['currentPage', 'lastPage', 'perPage', 'total']]);
    }
});

test('deployments list pages newest first', function () {
    [$user, , $app] = paginationFixture();
    $deployments = Deployment::factory()->count(30)->create(['team_id' => $app->team_id, 'application_id' => $app->id]);

    $response = $this->withToken(apiToken($user))
        ->getJson("/api/v1/applications/{$app->ulid}/deployments?per_page=10")
        ->assertOk()
        ->assertJsonPath('meta.lastPage', 3)
        ->assertJsonPath('meta.total', 30)
        ->assertJsonCount(10, 'data');

    expect($response->json('data.0.ulid'))->toBe($deployments->last()->ulid)
        ->and($response->json('data.0'))->toHaveKey('canRollback');
});

test('lists only show the token team records', function () {
    [$user] = paginationFixture();
    paginationFixture(); // another team with its own server

    $this->withToken(apiToken($user))
        ->getJson('/api/v1/servers')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});
