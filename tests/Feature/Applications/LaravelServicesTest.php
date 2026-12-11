<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\InstallLaravelServiceOnLive;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

/** @return array{user: User, app: Application} */
function servicesApp(bool $live = true, string $php = '8.3'): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create([
        'type' => AppType::Laravel,
        'slug' => 'shop',
        'php_version' => $php,
    ]);

    if ($live) {
        Deployment::factory()->for($app)->create(['team_id' => $team->id, 'status' => DeploymentStatus::Completed]);
    }

    return ['user' => $user, 'app' => $app];
}

function scriptRunning(FakeSshService $ssh, string $needle): string
{
    $script = collect($ssh->scripts)->first(fn (array $s) => str_contains($s['script'], $needle));
    expect($script)->not->toBeNull("No script containing [{$needle}] was run.");

    return $script['script'];
}

it('installs Horizon on a live app as upentra, so Composer runs package discovery and /horizon gets its routes', function (): void {
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp(php: '8.3');

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $script = scriptRunning($ssh, "require 'laravel/horizon'");

    // Composer skips scripts (package:discover) when run as root non-interactively: the cause of the 404.
    expect($script)->toContain('sudo -u upentra -H bash')
        ->toContain('"$PHP_BIN" "$COMPOSER_BIN" require \'laravel/horizon\' --no-interaction --update-no-dev')
        ->toContain("PHP_BIN='php8.3'")
        ->toContain('"$PHP_BIN" artisan package:discover')
        ->toContain('Upentra Horizon gate installed.')
        ->toContain('"$PHP_BIN" artisan optimize')
        ->toContain('"$PHP_BIN" artisan horizon:terminate')
        // Files an earlier root run left behind are handed back to upentra first.
        ->toContain('-user root -exec chown -h upentra')
        ->not->toMatch('/^\s*php artisan/m')
        ->not->toMatch('/^\s*composer require/m');

    // The .env with QUEUE_CONNECTION=redis is on the server before Horizon starts.
    expect($ssh->files)->toHaveKey(collect(array_keys($ssh->files))->first(fn (string $p) => str_ends_with($p, '.env')) ?? 'missing');
    $env = collect($ssh->files)->first(fn (string $c, string $p) => str_ends_with($p, '.env'));
    expect($env)->toContain('QUEUE_CONNECTION="redis"');

    expect(Worker::withoutTeamScope()->where('application_id', $app->id)->pluck('command')->all())
        ->toBe(['php8.3 artisan horizon']);
});

it('reports a failed install instead of claiming the service is running', function (): void {
    $ssh = FakeSshService::install();
    $ssh->respondTo("/require 'laravel\\/horizon'/", new CommandResult(1, 'Your requirements could not be resolved', false));
    ['user' => $user, 'app' => $app] = servicesApp();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertSessionHasNoErrors();

    expect(Worker::withoutTeamScope()->where('application_id', $app->id)->exists())->toBeFalse();

    // The install ran on the queue, so the panel learns of the failure from the status check.
    $ssh->respondTo('/::service-status::/', new CommandResult(0, '::status:: horizon not_installed', false));
    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/services/status")
        ->assertOk()
        ->assertJsonPath('services.horizon.state', 'problem')
        ->assertJsonPath('services.horizon.message', fn (string $m) => str_contains($m, 'Failed to install laravel/horizon') && str_contains($m, 'Repair'));
});

it('answers Install & Enable at once and installs on the queue, since Composer outlasts the proxy timeout', function (): void {
    Queue::fake();
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(collect($ssh->scripts)->contains(fn (array $s) => str_contains($s['script'], 'composer')))->toBeFalse();
    Queue::assertPushed(InstallLaravelServiceOnLive::class, fn (InstallLaravelServiceOnLive $job) => $job->appId === $app->id
        && $job->kind === 'service' && $job->target === 'horizon');

    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/services/status")
        ->assertOk()
        ->assertJsonPath('services.horizon.state', 'installing');

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/plugin", ['package' => 'laravel/telescope'])
        ->assertSessionHasNoErrors();
    Queue::assertPushed(InstallLaravelServiceOnLive::class, fn (InstallLaravelServiceOnLive $job) => $job->kind === 'plugin' && $job->target === 'laravel/telescope');
    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/services/status")
        ->assertJsonPath('plugins.laravel/telescope.state', 'installing');
});

it('creates a Supervisor queue:work program with the app PHP version', function (): void {
    FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp(php: '8.2');

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'queue', 'enabled' => true])
        ->assertSessionHasNoErrors();

    $worker = Worker::withoutTeamScope()->where('application_id', $app->id)->sole();
    expect($worker->command)->toBe('php8.2 artisan queue:work --sleep=3 --tries=3 --max-time=3600')
        ->and($worker->directory)->toBe('/home/upentra/apps/shop/current');
});

it('keeps one worker per service across deploys and fixes a stale PHP binary', function (): void {
    FakeSshService::install();
    ['app' => $app] = servicesApp(php: '8.3');
    $app->forceFill(['laravel_services' => ['horizon' => true, 'queue' => true]])->save();
    $horizon = new Worker(['team_id' => $app->team_id, 'server_id' => $app->server_id]);
    $horizon->fill(['application_id' => $app->id, 'command' => 'php8.4 artisan horizon', 'directory' => $app->path().'/current', 'processes' => 1])->save();

    app(LaravelAppSetup::class)->syncEnabledServices($app->fresh());
    app(LaravelAppSetup::class)->syncEnabledServices($app->fresh());

    expect(Worker::withoutTeamScope()->where('application_id', $app->id)->orderBy('id')->pluck('command')->all())->toBe([
        'php8.3 artisan horizon',
        'php8.3 artisan queue:work --sleep=3 --tries=3 --max-time=3600',
    ]);
});

it('installs packages on deploy when the release has no copy in vendor, without dev dependencies', function (): void {
    $script = app(ScriptRenderer::class)->render('deploy.install-laravel', [
        'appPath' => '/home/upentra/apps/shop',
        'release' => '/home/upentra/apps/shop/releases/1',
        'laravelPackages' => ['laravel/horizon'],
        'phpBin' => 'php8.3',
    ]);

    // A package only in require-dev is listed in composer.json but missing after `install --no-dev`.
    expect($script)->toContain("if [ ! -d 'vendor/laravel/horizon' ]; then")
        ->toContain('require \'laravel/horizon\' --no-interaction --update-no-dev')
        ->not->toContain('grep -qF \'"laravel/horizon"\' composer.json');
});

it('restarts Horizon and Reverb into the new release after the switch', function (): void {
    $script = app(ScriptRenderer::class)->render('deploy.activate-laravel', [
        'appPath' => '/home/upentra/apps/shop',
        'release' => '/home/upentra/apps/shop/releases/1',
        'phpBin' => 'php8.3',
        'reloadFpm' => true,
    ]);

    $switch = strpos($script, 'mv -Tf "$app/current.next" "$app/current"');
    expect(strpos($script, 'artisan queue:restart'))->toBeGreaterThan($switch)
        ->and(strpos($script, 'artisan horizon:terminate'))->toBeGreaterThan($switch)
        ->and(strpos($script, 'artisan reverb:restart'))->toBeGreaterThan($switch)
        ->and($script)->toContain('if [ -d "$release/vendor/laravel/horizon" ]; then');
});

it('gives Reverb browser-facing env on 443 and a local server port', function (): void {
    FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp(live: false);
    $app->domains()->create(['hostname' => 'shop.example.com', 'kind' => 'custom', 'is_primary' => true, 'team_id' => $app->team_id]);

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'reverb', 'enabled' => true])
        ->assertSessionHasNoErrors();

    $port = (string) $app->fresh()->laravel_services['reverb_port'];
    $env = $app->production()->variables()->pluck('value', 'key');
    expect($env->get('REVERB_HOST'))->toBe('shop.example.com')
        ->and($env->get('REVERB_PORT'))->toBe('443')
        ->and($env->get('REVERB_SCHEME'))->toBe('https')
        ->and($env->get('REVERB_SERVER_HOST'))->toBe('127.0.0.1')
        ->and($env->get('REVERB_SERVER_PORT'))->toBe($port)
        ->and($env->get('VITE_REVERB_APP_KEY'))->toBe($env->get('REVERB_APP_KEY'))
        ->and($env->get('VITE_REVERB_HOST'))->toBe('shop.example.com')
        ->and($env->get('VITE_REVERB_PORT'))->toBe('443');
});

it('proxies Reverb websockets and its HTTP API through nginx while Reverb is on', function (): void {
    ['app' => $app] = servicesApp(live: false);
    $site = app(SiteConfig::class);

    expect($site->render($app, AppType::Laravel))->not->toContain('/app/');

    $app->forceFill(['laravel_services' => ['reverb' => true, 'reverb_port' => 8081]])->save();
    $config = $site->render($app->fresh(), AppType::Laravel);

    expect($config)->toContain('location ^~ /app/ {')
        ->toContain('location ^~ /apps/ {')
        ->toContain('proxy_pass http://127.0.0.1:8081;')
        ->toContain('proxy_set_header Upgrade $http_upgrade;')
        ->toContain('proxy_set_header Connection "Upgrade";');
});

it('reports a service as active only when the server says it runs', function (): void {
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp();
    $app->forceFill(['laravel_services' => ['horizon' => true, 'queue' => true, 'reverb' => true, 'reverb_port' => 8080]])->save();
    foreach (['php8.3 artisan horizon', 'php8.3 artisan queue:work --sleep=3 --tries=3 --max-time=3600', 'php8.3 artisan reverb:start --host=127.0.0.1 --port=8080'] as $command) {
        (new Worker(['team_id' => $app->team_id, 'server_id' => $app->server_id]))
            ->fill(['application_id' => $app->id, 'command' => $command, 'directory' => $app->path().'/current', 'processes' => 1])->save();
    }

    $ssh->respondTo('/::service-status::/', new CommandResult(0, implode("\n", [
        '::status:: horizon no_route',
        '::status:: queue running',
        '::status:: reverb stopped',
    ]), false));

    $response = $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/services/status")->assertOk();

    expect($response->json('services.queue.state'))->toBe('running')
        ->and($response->json('services.horizon.state'))->toBe('problem')
        ->and($response->json('services.horizon.message'))->toContain('/horizon')
        ->and($response->json('services.reverb.state'))->toBe('problem');

    $script = scriptRunning($ssh, '::service-status::');
    expect($script)->toContain("supervisorctl status 'upentra-worker-")
        ->toContain('artisan route:list --path=horizon')
        ->toContain('artisan horizon:status')
        ->toContain('http://127.0.0.1:8080/');
});

it('does not check services the app has not enabled, nor let other teams ask', function (): void {
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = servicesApp();

    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/services/status")
        ->assertOk()
        ->assertJsonPath('services.horizon.state', 'off');
    expect($ssh->scripts)->toBe([]);

    $stranger = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $stranger->id]);
    $stranger->forceFill(['current_team_id' => $team->id])->save();
    $this->actingAs($stranger)->getJson("/apps/{$app->ulid}/laravel/services/status")->assertNotFound();
});
