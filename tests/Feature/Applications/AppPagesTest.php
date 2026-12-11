<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Models\Server;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->dns = FakeDns::install();
    $this->ssh = FakeSshService::install();
});

function pageOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

function memberOf(Application $app, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $app->team_id])->save();

    return $user;
}

it('lists the team apps with their latest deploy and address', function () {
    Queue::fake();
    $app = Application::factory()->create(['name' => 'shop', 'slug' => 'shop']);
    app(CreatePlatformDomain::class)->handle($app);
    app(QueueDeployment::class)->handle($app, 'manual');
    Application::factory()->create(['name' => 'someone-else']);

    $this->actingAs(pageOwner($app))->get('/apps')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('apps/index')
        ->has('apps', 1)
        ->where('apps.0.name', 'shop')
        ->where('apps.0.latestStatus', 'queued')
        ->where('apps.0.url', fn (string $url) => str_starts_with($url, 'http://shop-')));
});

it('shows an app with its deployment track, history and domains, never its secrets', function () {
    Queue::fake();
    $app = Application::factory()->type(AppType::Laravel)->create();
    app(CreatePlatformDomain::class)->handle($app);
    $done = Deployment::factory()->create(['application_id' => $app->id, 'commit_sha' => 'aaaaaaa']);
    $done->forceFill(['status' => DeploymentStatus::Completed, 'release_path' => $app->path().'/releases/'.$done->ulid])->save();
    $latest = app(QueueDeployment::class)->handle($app, 'manual');
    $latest->stages()->where('stage', 'cloning')->update(['status' => 'running', 'output' => 'Cloning into…']);

    $response = $this->actingAs(pageOwner($app))->get("/apps/{$app->ulid}");

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('apps/show')
        ->where('latestDeployment.ulid', $latest->ulid)
        ->where('latestDeployment.stages.0.stage', 'cloning')
        ->where('latestDeployment.stages.0.output', 'Cloning into…')
        ->has('deployments', 2)
        ->where('deployments.1.ulid', $done->ulid)
        ->has('domains', 1)
        ->where('domains.0.kind', 'platform')
        ->where('app.serverIp', Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4'))
        ->where('can.deploy', true)
        ->where('can.manageDomains', true));
    $response->assertDontSee($app->webhook_secret)->assertDontSee('test-private-key');
});

it('offers rollback only for kept releases that are not live', function () {
    $app = Application::factory()->create();
    $older = Deployment::factory()->create(['application_id' => $app->id]);
    $older->forceFill(['status' => DeploymentStatus::Completed, 'release_path' => '/r/1'])->save();
    $live = Deployment::factory()->create(['application_id' => $app->id]);
    $live->forceFill(['status' => DeploymentStatus::Completed, 'release_path' => '/r/2'])->save();

    $this->actingAs(pageOwner($app))->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('deployments.0.ulid', $live->ulid)->where('deployments.0.canRollback', false)
        ->where('deployments.1.ulid', $older->ulid)->where('deployments.1.canRollback', true));
});

it('lets viewers see the app but not change it', function () {
    $app = Application::factory()->create();

    $this->actingAs(memberOf($app, TeamRole::Viewer))->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('can.update', false)->where('can.deploy', false)->where('can.manageDomains', false)->where('can.delete', false));
});

it('offers only ready servers and the GitHub connection on the create page', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'name' => 'web-1']);
    Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'still-setting-up']);
    SourceControlAccount::query()->create(['user_id' => $owner->id, 'provider' => 'github', 'provider_user_id' => '1', 'username' => 'octo', 'token' => 't']);

    $this->actingAs($owner)->get('/apps/create')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('apps/create')
        ->has('servers', 1)->where('servers.0.name', 'web-1')
        ->where('github.username', 'octo'));
});

it('updates the branch, auto-deploy, health check path and type', function () {
    $app = Application::factory()->type(AppType::Static)->create();

    $this->actingAs(pageOwner($app))->patch("/apps/{$app->ulid}", [
        'branch' => 'release/v2', 'auto_deploy' => false, 'health_check_path' => '/up', 'type' => 'node',
    ])->assertRedirect();

    $app->refresh();
    expect($app->branch)->toBe('release/v2')
        ->and($app->auto_deploy)->toBeFalse()
        ->and($app->health_check_path)->toBe('/up')
        ->and($app->type)->toBe(AppType::Node)
        ->and($app->port_blue)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'app.updated')->exists())->toBeTrue();
});

it('rejects unsafe settings', function (array $input, string $field) {
    $app = Application::factory()->create();

    $this->actingAs(pageOwner($app))->patch("/apps/{$app->ulid}", [
        'branch' => 'main', 'auto_deploy' => true, 'health_check_path' => '/', 'type' => 'laravel', ...$input,
    ])->assertSessionHasErrors($field);
})->with([
    'branch option' => [['branch' => '--upload-pack=x'], 'branch'],
    'branch with dots' => [['branch' => 'a..b'], 'branch'],
    'relative health path' => [['health_check_path' => 'up'], 'health_check_path'],
    'health path with space' => [['health_check_path' => '/up now'], 'health_check_path'],
    'unknown type' => [['type' => 'cobol'], 'type'],
]);

it('deletes an app and cleans up the server, DNS and GitHub', function () {
    $app = Application::factory()->create(['slug' => 'shop', 'repository_full_name' => 'acme/shop', 'repository_provider' => 'github']);
    $app->forceFill(['github_deploy_key_id' => 77, 'github_hook_id' => 99])->save();
    $platform = app(CreatePlatformDomain::class)->handle($app);
    $owner = pageOwner($app);
    SourceControlAccount::query()->create(['user_id' => $owner->id, 'provider' => 'github', 'provider_user_id' => '1', 'username' => 'octo', 'token' => 't']);
    Http::fake(['api.github.com/*' => Http::response(null, 204)]);

    $this->actingAs($owner)->delete("/apps/{$app->ulid}", ['confirm' => $app->name])->assertRedirect('/apps');

    expect(Application::withoutTeamScope()->find($app->id))->toBeNull()
        ->and(Domain::withoutTeamScope()->exists())->toBeFalse()
        ->and($this->dns->records)->not->toHaveKey($platform->hostname)
        ->and(AuditLog::query()->where('action', 'app.deleted')->exists())->toBeTrue();
    $this->ssh->assertRanScriptContaining("app='/home/upentra/apps/shop'");
    $this->ssh->assertRanScriptContaining('rm -rf -- "$app"');
    $this->ssh->assertRanScriptContaining("rm -f '/etc/nginx/sites-enabled/upentra-shop.conf'");
    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/keys/77'));
    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/hooks/99'));
});

it('asks for the app name before deleting', function () {
    $app = Application::factory()->create();

    $this->actingAs(pageOwner($app))->delete("/apps/{$app->ulid}", ['confirm' => 'nope'])->assertSessionHasErrors('confirm');
    $this->actingAs(memberOf($app, TeamRole::Viewer))->delete("/apps/{$app->ulid}", ['confirm' => $app->name])->assertForbidden();
    expect(Application::withoutTeamScope()->find($app->id))->not->toBeNull();
});

it('stops a queued deploy of a deleted app', function () {
    Queue::fake();
    $app = Application::factory()->create();
    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $this->actingAs(pageOwner($app))->delete("/apps/{$app->ulid}", ['confirm' => $app->name]);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled);
});

it('lists the apps on a server page', function () {
    $app = Application::factory()->create(['name' => 'shop']);

    $this->actingAs(pageOwner($app))->get('/servers/'.Server::withoutTeamScope()->whereKey($app->server_id)->value('ulid'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('apps.0.name', 'shop'));
});
