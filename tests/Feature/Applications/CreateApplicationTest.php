<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PortAllocator;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

/** @return array{0: User, 1: Server} */
function ownerWithReadyServer(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    return [$owner, $server];
}

function appInput(Server $server, array $overrides = []): array
{
    return [
        'name' => 'shop',
        'server' => $server->ulid,
        'type' => 'auto',
        'database' => 'mysql',
        'repository_url' => 'https://github.com/acme/shop.git',
        'branch' => 'main',
        ...$overrides,
    ];
}

it('creates an app with a deploy key, webhook secret, production environment and ports', function () {
    [$owner, $server] = ownerWithReadyServer();

    $this->actingAs($owner)->post('/apps', appInput($server))->assertRedirect();

    $app = Application::withoutTeamScope()->sole();
    expect($app->slug)->toBe('shop')
        ->and($app->server_id)->toBe($server->id)
        ->and($app->deploy_key_public)->toStartWith('ssh-ed25519 ')
        ->and($app->deploy_key_private)->toContain('OPENSSH PRIVATE KEY')
        ->and(strlen($app->webhook_secret))->toBe(40)
        ->and($app->environments()->pluck('name')->all())->toBe(['production'])
        ->and($app->port_blue)->toBeGreaterThanOrEqual(3000)
        ->and($app->port_green)->toBe($app->port_blue + 1)
        ->and(AuditLog::query()->where('action', 'app.created')->exists())->toBeTrue();
});

it('gives each app on a server its own slug and ports', function () {
    [$owner, $server] = ownerWithReadyServer();

    $this->actingAs($owner)->post('/apps', appInput($server));
    $this->actingAs($owner)->post('/apps', appInput($server));

    $apps = Application::withoutTeamScope()->orderBy('id')->get();
    expect($apps->pluck('slug')->all())->toBe(['shop', 'shop-2'])
        ->and(array_intersect([$apps[0]->port_blue, $apps[0]->port_green], [$apps[1]->port_blue, $apps[1]->port_green]))->toBe([]);
});

it('allocates ports that are free on the server', function () {
    [, $server] = ownerWithReadyServer();
    Application::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id, 'port_blue' => 3000, 'port_green' => 3001]);

    expect(app(PortAllocator::class)->allocate($server))->toBe([3002, 3003]);
});

it('only deploys to ready servers of the team', function () {
    [$owner, $server] = ownerWithReadyServer();
    $theirs = Server::factory()->ready()->create();
    $pending = Server::factory()->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Provisioning]);

    $this->actingAs($owner)->post('/apps', appInput($theirs))->assertSessionHasErrors(['server' => 'Choose one of your ready servers.']);
    $this->actingAs($owner)->post('/apps', appInput($pending))->assertSessionHasErrors(['server' => 'Choose one of your ready servers.']);
});

it('accepts only remote https or ssh Git URLs', function (string $url) {
    [$owner, $server] = ownerWithReadyServer();

    $this->actingAs($owner)->post('/apps', appInput($server, ['repository_url' => $url]))
        ->assertSessionHasErrors('repository_url');
})->with(['file:///etc/passwd', '/srv/repo', 'http://github.com/a/b.git', 'ext::sh -c id', '--upload-pack=touch /tmp/x', 'https://github.com/a/b.git; id']);

it('lets developers create apps but not viewers', function () {
    [$owner, $server] = ownerWithReadyServer();
    $viewer = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $owner->current_team_id])->save();

    $this->actingAs($viewer)->post('/apps', appInput($server))->assertForbidden();
});

it("returns 404 for another team's app", function () {
    [$owner] = ownerWithReadyServer();
    $theirs = Application::factory()->create();

    $this->actingAs($owner)->get("/apps/{$theirs->ulid}")->assertNotFound();
});

it('never reuses the slug of a deleted app on the same server', function () {
    [$owner, $server] = ownerWithReadyServer();
    $this->actingAs($owner)->post('/apps', appInput($server))->assertRedirect();
    Application::withoutTeamScope()->sole()->delete();

    $this->actingAs($owner)->post('/apps', appInput($server))->assertRedirect();

    expect(Application::withoutTeamScope()->latest('id')->value('slug'))->toBe('shop-2');
});
