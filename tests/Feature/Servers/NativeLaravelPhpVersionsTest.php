<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\Stages\ActivateStage;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Scheduling\Actions\SaveCronJob;
use App\Domains\Scheduling\Actions\SaveWorker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;

function makePhpOwner(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return ['user' => $user, 'team' => $team];
}

it('inventories installed PHP-FPM services and PHP extensions on a server', function (): void {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/::php::/', new CommandResult(
        output: implode("\n", [
            '::php::8.2|8.2.28|php8.2-fpm|1|active|1|bcmath,ctype,curl,dom,fileinfo,mbstring,openssl,pdo,redis,tokenizer,xml',
            '::php::8.4|8.4.5|php8.4-fpm|1|active|1|bcmath,ctype,curl,dom,fileinfo,mbstring,openssl,pdo,tokenizer',
        ]),
        exitCode: 0,
        timedOut: false,
    ));

    ['user' => $user, 'team' => $team] = makePhpOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);

    $response = $this->actingAs($user)
        ->postJson("/servers/{$server->ulid}/php/inventory")
        ->assertOk();

    $inventory = $response->json('phpInventory');
    expect($inventory)->toHaveCount(2)
        ->and($inventory[0]['version'])->toBe('8.2')
        ->and($inventory[0]['fpmService'])->toBe('php8.2-fpm')
        ->and($inventory[0]['fpmStatus'])->toBe('active')
        ->and($inventory[0]['socketReady'])->toBeTrue()
        ->and($inventory[0]['missingLaravelExtensions'])->toBe([])
        ->and($inventory[1]['version'])->toBe('8.4')
        ->and($inventory[1]['missingLaravelExtensions'])->toBe(['xml']);

    expect($server->fresh()->php_inventory)->toHaveCount(2)
        ->and($server->fresh()->php_inventory_at)->not->toBeNull();
});

it('installs a specific PHP version with FPM and extensions and rejects unsupported versions', function (): void {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/::php::/', new CommandResult(
        output: '::php::8.2|8.2.28|php8.2-fpm|1|active|1|bcmath,ctype,curl,dom,fileinfo,mbstring,openssl,pdo,tokenizer,xml',
        exitCode: 0,
        timedOut: false,
    ));

    ['user' => $user, 'team' => $team] = makePhpOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);

    $this->actingAs($user)
        ->post("/servers/{$server->ulid}/php/install", ['version' => '8.2'])
        ->assertRedirect();

    $ranInstall = collect($ssh->scripts)->contains(fn ($call) => str_contains($call['script'], 'php${ver}-fpm') && str_contains($call['script'], "ver='8.2'") && str_contains($call['script'], 'systemctl enable --now'));
    expect($ranInstall)->toBeTrue()
        ->and($server->fresh()->php_inventory[0]['version'])->toBe('8.2');

    $this->actingAs($user)
        ->post("/servers/{$server->ulid}/php/install", ['version' => '7.4'])
        ->assertSessionHasErrors('version');
});

it('runs two Laravel sites side by side bound to different PHP versions across web, Composer, Artisan, workers, and cron', function (): void {
    FakeSshService::install();

    ['user' => $user, 'team' => $team] = makePhpOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);

    $siteA = Application::factory()->for($team)->for($server)->create([
        'name' => 'legacy-shop',
        'slug' => 'legacy-shop',
        'type' => AppType::Laravel,
        'php_version' => '8.2',
    ]);
    $siteB = Application::factory()->for($team)->for($server)->create([
        'name' => 'modern-api',
        'slug' => 'modern-api',
        'type' => AppType::Laravel,
        'php_version' => '8.4',
    ]);

    $siteConfig = app(SiteConfig::class);
    $nginxA = $siteConfig->render($siteA, AppType::Laravel, null);
    $nginxB = $siteConfig->render($siteB, AppType::Laravel, null);

    expect($nginxA)->toContain('fastcgi_pass unix:/run/php/php8.2-fpm.sock;')
        ->and($nginxA)->not->toContain('php8.4-fpm.sock')
        ->and($nginxB)->toContain('fastcgi_pass unix:/run/php/php8.4-fpm.sock;')
        ->and($nginxB)->not->toContain('php8.2-fpm.sock');

    $renderer = app(ScriptRenderer::class);
    $installA = $renderer->render('deploy.install-laravel', [
        'appPath' => $siteA->path(),
        'release' => $siteA->path().'/releases/1',
        'phpBin' => PhpVersionManager::binaryFor($siteA->phpVersion()),
    ]);
    $installB = $renderer->render('deploy.install-laravel', [
        'appPath' => $siteB->path(),
        'release' => $siteB->path().'/releases/1',
        'phpBin' => PhpVersionManager::binaryFor($siteB->phpVersion()),
    ]);
    expect($installA)->toContain("PHP_BIN='php8.2'")->toContain('"$PHP_BIN" "$COMPOSER_BIN" install')
        ->and($installB)->toContain("PHP_BIN='php8.4'")->toContain('"$PHP_BIN" "$COMPOSER_BIN" install');

    $activateA = $renderer->render('deploy.activate-laravel', [
        'appPath' => $siteA->path(),
        'release' => $siteA->path().'/releases/1',
        'reloadFpm' => true,
        'phpBin' => PhpVersionManager::binaryFor($siteA->phpVersion()),
        'fpmService' => PhpVersionManager::fpmServiceFor($siteA->phpVersion()),
    ]);
    $activateB = $renderer->render('deploy.activate-laravel', [
        'appPath' => $siteB->path(),
        'release' => $siteB->path().'/releases/1',
        'reloadFpm' => true,
        'phpBin' => PhpVersionManager::binaryFor($siteB->phpVersion()),
        'fpmService' => PhpVersionManager::fpmServiceFor($siteB->phpVersion()),
    ]);
    expect($activateA)->toContain("PHP_BIN='php8.2'")->toContain("FPM_SERVICE='php8.2-fpm'")
        ->and($activateB)->toContain("PHP_BIN='php8.4'")->toContain("FPM_SERVICE='php8.4-fpm'");

    [$workerA] = app(SaveWorker::class)->handle($server, ['queue_for' => $siteA->ulid, 'processes' => 1], by: $user);
    [$workerB] = app(SaveWorker::class)->handle($server, ['queue_for' => $siteB->ulid, 'processes' => 1], by: $user);
    expect($workerA->command)->toStartWith('php8.2 artisan queue:work')
        ->and($workerB->command)->toStartWith('php8.4 artisan queue:work');

    [$cronA] = app(SaveCronJob::class)->handle($server, ['scheduler_for' => $siteA->ulid], by: $user);
    [$cronB] = app(SaveCronJob::class)->handle($server, ['scheduler_for' => $siteB->ulid], by: $user);
    expect($cronA->command)->toContain('php8.2 artisan schedule:run')
        ->and($cronB->command)->toContain('php8.4 artisan schedule:run');
});

it('aborts rollout and includes symlink restoration when php-fpm service reload fails', function (): void {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/systemctl reload "\$FPM_SERVICE"/', new CommandResult(
        output: "::previous:: /home/upentra/apps/failing-site/releases/prev\nFailed to reload php8.2-fpm; restored previous release.",
        exitCode: 1,
        timedOut: false,
    ));

    ['team' => $team] = makePhpOwner();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create([
        'name' => 'failing-site',
        'slug' => 'failing-site',
        'type' => AppType::Laravel,
        'php_version' => '8.2',
    ]);
    $deployment = Deployment::factory()->for($app)->create(['team_id' => $team->id]);
    $context = DeploymentContext::for($deployment);
    $context->type = AppType::Laravel;

    $rendered = app(ScriptRenderer::class)->render('deploy.activate-laravel', [
        'appPath' => $app->path(),
        'release' => $context->releasePath,
        'reloadFpm' => true,
        'phpBin' => 'php8.2',
        'fpmService' => 'php8.2-fpm',
    ]);
    expect($rendered)
        ->toContain('if ! sudo systemctl reload "$FPM_SERVICE"; then')
        ->toContain('ln -sfn "$previous" "$app/current.next"')
        ->toContain('exit 1');

    expect(fn () => app(ActivateStage::class)->run($context))
        ->toThrow(DeploymentFailed::class, "Couldn't switch to the new release.");
});
