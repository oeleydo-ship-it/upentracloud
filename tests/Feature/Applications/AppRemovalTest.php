<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'webtest']);
    $this->site = Application::factory()->type(AppType::Node)->create([
        'server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'formbricks', 'slug' => 'formbricks',
    ]);
});

function deleteAndTakeRemovalJob(Application $app, User $by): RemoveAppFromServer
{
    app(DeleteApplication::class)->handle($app, $by);

    return Queue::pushed(RemoveAppFromServer::class)->last();
}

function removalScript(array $data): string
{
    return app(ScriptRenderer::class)->render('deploy.remove-app', [
        'slug' => 'formbricks', 'appPath' => '/home/upentra/apps/formbricks', 'certificates' => [], 'project' => null, ...$data,
    ]);
}

it('renders a removal script that always reaches the app folder and refuses any other path', function () {
    $script = removalScript(['certificates' => ['forms.example.com'], 'project' => 'formbricks-app']);

    expect($script)
        ->toContain("slug='formbricks'")
        ->toContain("app='/home/upentra/apps/formbricks'")
        ->toContain('[[ "$slug" =~ ^[a-z0-9][a-z0-9-]*$ && "$app" == "/home/upentra/apps/$slug" && "$(realpath -m -- "$app")" == "$app" ]]')
        ->toContain('projects=("$slug-blue" "$slug-green")')
        ->toContain('projects+=("$slug-app")')
        ->toContain('docker volume rm "$volume"')
        ->toContain('pm2 delete "$1"')
        ->toContain("certbot delete --cert-name 'forms.example.com'")
        ->toContain('rm -rf -- "$app"')
        ->toContain('Clean-up incomplete:');

    // Failures are collected, not fatal: nothing before the folder removal can `exit`,
    // and certificates go only once nginx reloaded without the site.
    $beforeRm = substr($script, strpos($script, 'failed=()'), strpos($script, 'rm -rf -- "$app"') - strpos($script, 'failed=()'));
    expect($beforeRm)->not->toMatch('/\bexit\b/')
        ->and($beforeRm)->toContain('failed+=("nginx reload")')
        ->and(strpos($script, 'if [ "$nginx_reloaded" = 1 ]'))->toBeLessThan(strpos($script, 'certbot delete'))
        ->and(strpos($script, 'rm -rf -- "$app"'))->toBeLessThan(strpos($script, 'exit 1', strpos($script, 'failed=()')));

    // A Git app has no marketplace compose project.
    expect(removalScript([]))->not->toContain('projects+=("$slug-app")');
});

it('removes the folder, processes and owned database when an app is deleted', function () {
    app(AppDatabaseProvisioner::class)->createAndAttach($this->site, AppType::Node, DatabaseEngine::MySql, $this->owner, enforcePlan: false);
    $own = DatabaseInstance::withoutTeamScope()->where('application_id', $this->site->id)->sole();

    $job = deleteAndTakeRemovalJob($this->site, $this->owner);
    expect($this->site->fresh()->trashed())->toBeTrue();
    app()->call([$job, 'handle']);

    $this->ssh->assertRanScriptContaining("app='/home/upentra/apps/formbricks'");
    $this->ssh->assertRanScriptContaining('rm -rf -- "$app"');
    $this->ssh->assertRanScriptContaining("DROP DATABASE IF EXISTS `{$own->name}`");
    expect(Application::withoutTeamScope()->withTrashed()->find($this->site->id))->toBeNull()
        ->and(DatabaseInstance::withoutTeamScope()->whereKey($own->id)->exists())->toBeFalse()
        ->and(DatabaseUser::withoutTeamScope()->where('application_id', $this->site->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'app.removed_from_server')->where('changes->path', '/home/upentra/apps/formbricks')->exists())->toBeTrue();
});

it('never drops databases or logins the user made themselves', function () {
    app(AppDatabaseProvisioner::class)->createAndAttach($this->site, AppType::Node, DatabaseEngine::MySql, $this->owner, enforcePlan: false);
    $appUser = DatabaseUser::withoutTeamScope()->where('application_id', $this->site->id)->sole();
    // The user's own database, which they also granted the app's login on.
    $theirs = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'reports']);
    $appUser->databases()->attach($theirs);
    $theirUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'analyst']);

    app()->call([deleteAndTakeRemovalJob($this->site, $this->owner), 'handle']);

    expect($theirs->fresh())->not->toBeNull()
        ->and($theirUser->fresh())->not->toBeNull()
        ->and($appUser->fresh())->not->toBeNull()
        ->and($appUser->fresh()->application_id)->toBeNull();
    $dropped = collect($this->ssh->scripts)->pluck('script')->implode("\n");
    expect($dropped)->not->toContain('DROP DATABASE IF EXISTS `reports`')->not->toContain("DROP USER IF EXISTS 'analyst'");
});

it('keeps an unreachable server\'s clean-up visible and retryable', function () {
    app(AppDatabaseProvisioner::class)->createAndAttach($this->site, AppType::Node, DatabaseEngine::MySql, $this->owner, enforcePlan: false);
    $job = deleteAndTakeRemovalJob($this->site, $this->owner);
    $this->ssh->failConnections();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Server cleanup failed');
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);

    $app = Application::withoutTeamScope()->onlyTrashed()->findOrFail($this->site->id);
    expect($app->removal_error)->not->toBeEmpty()
        ->and($app->removal_failed_at)->not->toBeNull()
        ->and(DatabaseInstance::withoutTeamScope()->where('application_id', $app->id)->exists())->toBeTrue()
        // One audit event per failure, not one per automatic retry.
        ->and(AuditLog::query()->where('action', 'app.removal_failed')->count())->toBe(1);

    $this->actingAs($this->owner)->get('/apps')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('apps', 0)
        ->where('removals.0.name', 'formbricks')
        ->where('removals.0.path', '/home/upentra/apps/formbricks')
        ->where('removals.0.error', $app->removal_error)
        ->where('removals.0.canRetry', true));

    // The server is back: the user retries from App Platform.
    $this->ssh = FakeSshService::install();
    $this->actingAs($this->owner)->post("/apps/{$app->ulid}/removal/retry")->assertRedirect('/apps');
    expect($app->fresh()->removal_error)->toBeNull();
    app()->call([Queue::pushed(RemoveAppFromServer::class)->last(), 'handle']);

    expect(Application::withoutTeamScope()->withTrashed()->find($app->id))->toBeNull()
        ->and(DatabaseInstance::withoutTeamScope()->where('application_id', $app->id)->exists())->toBeFalse();
    $this->actingAs($this->owner)->get('/apps')->assertInertia(fn (AssertableInertia $page) => $page->has('removals', 0));
});

it('reports which steps failed and still drops the owned database', function () {
    app(AppDatabaseProvisioner::class)->createAndAttach($this->site, AppType::Node, DatabaseEngine::MySql, $this->owner, enforcePlan: false);
    $job = deleteAndTakeRemovalJob($this->site, $this->owner);
    $this->ssh->respondTo('/Inventory by exact Compose/', new CommandResult(1, "Clean-up incomplete: nginx reload,pm2 formbricks-blue\n", false));

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'nginx reload,pm2 formbricks-blue');
    expect($this->site->fresh()->removal_error)->toBe('Could not remove from the server: nginx reload,pm2 formbricks-blue.')
        ->and(DatabaseInstance::withoutTeamScope()->where('application_id', $this->site->id)->exists())->toBeFalse();
});

it('does not let another team retry a removal', function () {
    deleteAndTakeRemovalJob($this->site, $this->owner);
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($stranger)->post("/apps/{$this->site->ulid}/removal/retry")->assertNotFound();
});

it('lists leftover folders without touching them', function () {
    $this->site->forceDelete();
    Application::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'slug' => 'shop']);
    $this->ssh->respondTo('/ls -1/', new CommandResult(0, "formbricks\nshop\n", false));

    $this->artisan('apps:remove-leftovers', ['server' => 'webtest'])
        ->expectsOutputToContain('/home/upentra/apps/formbricks')
        ->doesntExpectOutputToContain('/home/upentra/apps/shop')
        ->assertSuccessful();
    expect($this->ssh->scripts)->toBeEmpty();
});

it('removes a leftover folder only after confirmation', function () {
    $this->site->forceDelete();

    $this->artisan('apps:remove-leftovers', ['server' => 'webtest', 'slug' => 'formbricks'])
        ->expectsConfirmation('Permanently remove /home/upentra/apps/formbricks, its nginx site, processes and containers on webtest?', 'no')
        ->assertSuccessful();
    expect($this->ssh->scripts)->toBeEmpty();

    $this->artisan('apps:remove-leftovers', ['server' => 'webtest', 'slug' => 'formbricks', '--force' => true])->assertSuccessful();
    $this->ssh->assertRanScriptContaining("app='/home/upentra/apps/formbricks'");
    $this->ssh->assertRanScriptContaining('projects+=("$slug-app")');
    expect(AuditLog::query()->where('action', 'app.leftovers_removed')->exists())->toBeTrue();
});

it('refuses unsafe or live folders', function (string $slug) {
    $this->artisan('apps:remove-leftovers', ['server' => 'webtest', 'slug' => $slug, '--force' => true])->assertFailed();
    expect($this->ssh->scripts)->toBeEmpty();
})->with(['live app' => 'formbricks', 'parent dir' => '..', 'nested' => 'a/b', 'absolute' => '/etc', 'upper case' => 'Shop', 'empty-ish' => '-x']);

it('finishes an unfinished deletion, databases included', function () {
    app(AppDatabaseProvisioner::class)->createAndAttach($this->site, AppType::Node, DatabaseEngine::MySql, $this->owner, enforcePlan: false);
    deleteAndTakeRemovalJob($this->site, $this->owner);

    $this->artisan('apps:remove-leftovers', ['server' => 'webtest', 'slug' => 'formbricks', '--force' => true])->assertSuccessful();

    expect(Application::withoutTeamScope()->withTrashed()->find($this->site->id))->toBeNull()
        ->and(DatabaseInstance::withoutTeamScope()->where('application_id', $this->site->id)->exists())->toBeFalse();
});
