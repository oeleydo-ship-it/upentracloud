<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/** @return array{User, Server, Application, Deployment} */
function apiFixture(): array
{
    $user = User::factory()->withPersonalTeam()->create();
    $teamId = $user->currentTeam->id;
    $server = Server::factory()->create(['team_id' => $teamId, 'status' => ServerStatus::Ready]);
    $app = Application::factory()->create(['team_id' => $teamId, 'server_id' => $server->id]);
    $deployment = Deployment::factory()->create(['team_id' => $teamId, 'application_id' => $app->id]);

    return [$user, $server, $app, $deployment];
}

test('every v1 route rejects a token without its ability', function () {
    [$user, $server, $app, $deployment] = apiFixture();
    $plain = apiToken($user, []);

    $routes = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => str_starts_with((string) $route->getName(), 'api.v1.'));
    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $uri = '/'.str_replace(
            ['{server}', '{application}', '{deployment}'],
            [$server->ulid, $app->ulid, $deployment->ulid],
            $route->uri(),
        );
        $method = $route->methods()[0];

        $this->withToken($plain)->json($method, $uri)
            ->assertForbidden()
            // Path, not exact JSON: with APP_DEBUG on, Laravel adds the exception trace.
            ->assertJsonPath('message', 'Invalid ability provided.');
    }
});

test('unauthenticated v1 request is a json 401', function () {
    $this->getJson('/api/v1/servers')
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);

    // Even without an Accept header, api/* never answers with HTML or a login redirect.
    $this->get('/api/v1/servers')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json');
});

test('another team ulid is a json 404', function () {
    [$user] = apiFixture();
    [, $otherServer, $otherApp] = apiFixture();
    $plain = apiToken($user, ['read', 'deploy']);

    $this->withToken($plain)->getJson("/api/v1/servers/{$otherServer->ulid}")->assertNotFound()->assertJsonStructure(['message']);
    $this->withToken($plain)->getJson("/api/v1/applications/{$otherApp->ulid}")->assertNotFound()->assertJsonStructure(['message']);
});

test('rollback to a deployment of a different app is a json 404', function () {
    [$user, $server, $app] = apiFixture();
    $sibling = Application::factory()->create(['team_id' => $app->team_id, 'server_id' => $server->id]);
    $siblingDeployment = Deployment::factory()->create(['team_id' => $app->team_id, 'application_id' => $sibling->id]);

    $this->withToken(apiToken($user, ['deploy']))
        ->postJson("/api/v1/applications/{$app->ulid}/deployments/{$siblingDeployment->ulid}/rollback")
        ->assertNotFound();
});

test('reboot of a server that is not ready is a json 422', function () {
    [$user, $server] = apiFixture();
    $server->forceFill(['status' => ServerStatus::Provisioning])->save();

    $this->withToken(apiToken($user, ['write']))
        ->postJson("/api/v1/servers/{$server->ulid}/reboot")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('server');
});

test('viewer role with a deploy token cannot deploy', function () {
    [, $server, $app] = apiFixture();
    $viewer = serverMember($server, TeamRole::Viewer);

    $this->withToken(apiToken($viewer, ['deploy']))
        ->postJson("/api/v1/applications/{$app->ulid}/deploy")
        ->assertForbidden();
});
