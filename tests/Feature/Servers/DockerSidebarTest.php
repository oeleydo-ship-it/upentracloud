<?php

declare(strict_types=1);

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\Steps\MarkServerReady;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\InstallDocker;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function dockerOwner(): User
{
    return User::factory()->withPersonalTeam()->create();
}

it('shows Docker in the sidebar only once a server of the team has Docker', function () {
    $owner = dockerOwner();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'docker_installed_at' => null]);

    $this->actingAs($owner)->get('/servers')->assertInertia(fn (Assert $page) => $page->where('hasDocker', false));

    $server->forceFill(['docker_installed_at' => now()])->save();

    $this->actingAs($owner)->get('/servers')->assertInertia(fn (Assert $page) => $page->where('hasDocker', true));
});

it('ignores other teams\' Docker servers', function () {
    $owner = dockerOwner();
    Server::factory()->ready()->create(['docker_installed_at' => now()]);

    $this->actingAs($owner)->get('/servers')->assertInertia(fn (Assert $page) => $page->where('hasDocker', false));
});

it('lists the servers with Docker, or opens the only one directly', function () {
    $owner = dockerOwner();
    $one = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'name' => 'web-1', 'docker_installed_at' => now()]);
    Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'name' => 'no-docker', 'docker_installed_at' => null]);

    $this->actingAs($owner)->get('/docker')->assertRedirect("/servers/{$one->ulid}/tools?tab=docker");

    $two = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'name' => 'web-2', 'docker_installed_at' => now()]);

    $this->actingAs($owner)->get('/docker')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('docker/index')
        ->has('servers', 2)
        ->where('servers.0.name', 'web-1')
        ->where('servers.0.url', "/servers/{$one->ulid}/tools?tab=docker")
        ->where('servers.1.name', 'web-2'));
});

it('marks Docker installed when provisioning finishes, since provisioning installs it', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Provisioning, 'docker_installed_at' => null]);

    (new MarkServerReady($server->id))->handle();

    expect($server->fresh()->docker_installed_at)->not->toBeNull();
});

it('marks Docker installed after a successful install, not after a failed one', function (int $exit, bool $installed) {
    FakeSshService::install()->respondTo('/docker-ce/', new CommandResult($exit, "done\n", false));
    $server = Server::factory()->ready()->create(['docker_installed_at' => null]);

    (new InstallDocker($server->id, null))->handle(app(TaskRunner::class), app(ScriptRenderer::class));

    expect($server->fresh()->docker_installed_at !== null)->toBe($installed);
})->with([
    'installed' => [0, true],
    'failed' => [1, false],
]);

it('keeps the Docker flag in step with what the Docker tab finds', function () {
    confirmedIdentity();
    $ssh = FakeSshService::install();
    $owner = dockerOwner();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'docker_installed_at' => null]);
    $url = route('servers.tools.docker', ['server' => $server->ulid]);

    $ssh->respondTo('/DOCKER_MISSING/', new CommandResult(0, "C:{\"ID\":\"abc\",\"Names\":\"x\"}\n", false));
    $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('installed', true);
    expect($server->fresh()->docker_installed_at)->not->toBeNull();

    FakeSshService::install()->respondTo('/DOCKER_MISSING/', new CommandResult(0, "DOCKER_MISSING\n", false));
    $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('installed', false);
    expect($server->fresh()->docker_installed_at)->toBeNull();
});
