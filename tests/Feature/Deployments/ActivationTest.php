<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\Stages\HealthCheckStage;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;

function nodeServer(string $health = "::http:: 200\n", int $healthExit = 0): FakeSshService
{
    $package = base64_encode(json_encode(['scripts' => ['start' => 'node server.js']]));

    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("package.json\nserver.js\n")."\n::package:: {$package}\n", false))
        ->respondTo('/http_code/', new CommandResult($healthExit, $health, false));
}

function phpServer(string $previous, string $health = "::http:: 200\n", int $healthExit = 0): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/php artisan migrate --force/', new CommandResult(0, "::previous:: {$previous}\n", false))
        ->respondTo('/http_code/', new CommandResult($healthExit, $health, false));
}

function nodeApp(?string $activeColor = null): Application
{
    $app = Application::factory()->type(AppType::Node)->create(['slug' => 'api', 'name' => 'api', 'health_check_path' => '/up']);
    $app->forceFill(['active_color' => $activeColor])->save();

    return $app;
}

function scriptsRun(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

it('starts the first release on blue and points nginx at it after the health check', function () {
    $ssh = nodeServer();
    $app = nodeApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed)
        ->and($deployment->fresh()->color)->toBe('blue')
        ->and($app->fresh()->active_color)->toBe('blue');
    $all = scriptsRun($ssh);
    expect($all)->toContain("--name 'api-blue'")
        ->toContain("PORT='{$app->port_blue}'")
        ->toContain("'http://127.0.0.1:{$app->port_blue}/up'")
        ->toContain("'server 127.0.0.1:{$app->port_blue};'")
        ->toContain('proxy_pass http://upentra_api;');
    expect(strpos($all, 'http_code'))->toBeLessThan(strpos($all, "'server 127.0.0.1:"));
});

it('starts the next release on the idle color and stops the old one', function () {
    $ssh = nodeServer();
    $app = nodeApp('blue');

    app(QueueDeployment::class)->handle($app, 'manual');

    expect($app->fresh()->active_color)->toBe('green');
    $all = scriptsRun($ssh);
    expect($all)->toContain("--name 'api-green'")
        ->toContain("'server 127.0.0.1:{$app->port_green};'")
        ->toMatch("/name='api-blue'\npm2 delete/");
});

it('keeps the old color serving when the new one fails its health check', function () {
    $ssh = nodeServer("::http:: 502\n::http:: 502\n::http:: 502\n", 1);
    $app = nodeApp('blue');

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("The new release didn't pass its health check (HTTP 502). The previous release is still serving.")
        ->and($app->fresh()->active_color)->toBe('blue');
    $all = scriptsRun($ssh);
    expect($all)->not->toContain("'server 127.0.0.1:")
        ->toMatch("/name='api-green'\npm2 delete/");
});

it('rolls a php app back to the previous release when the health check fails', function () {
    $previous = '/home/upentra/apps/shop/releases/01JOLDRELEASE00000000000000';
    $ssh = phpServer($previous, "::http:: 500\n", 1);
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'shop', 'name' => 'shop']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe("The new release didn't pass its health check (HTTP 500). The previous release is still serving.");
    expect(scriptsRun($ssh))->toContain('That release is no longer on the server')->toContain("release='{$previous}'");
});

it('checks php apps through nginx with the internal hostname', function () {
    $ssh = phpServer('');
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'shop', 'name' => 'shop']);

    app(QueueDeployment::class)->handle($app, 'manual');

    expect(scriptsRun($ssh))->toContain("Host: \"'shop.upentra.internal'")
        ->toContain('server_name shop.upentra.internal;')
        ->toContain('root /home/upentra/apps/shop/current/public;');
});

it('fails the first php release cleanly when there is nothing to roll back to', function () {
    $ssh = phpServer('', "::http:: 000\n", 1);
    $app = Application::factory()->type(AppType::Laravel)->create();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe("The new release didn't pass its health check (no response).")
        ->and(scriptsRun($ssh))->not->toContain('That release is no longer on the server');
});

it('stops instead of starting a node app without a value its env file can not hold', function () {
    $ssh = nodeServer();
    $app = nodeApp();
    $app->production()->variables()->create(['key' => 'MIXED', 'value' => "it's \"all\" `here`"]);

    $deployment = app(QueueDeployment::class)->handle($app->fresh(), 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("MIXED: Node env files can't hold a value with ', ` and \" all in it. Change it in the Environment tab, then deploy again.")
        ->and(scriptsRun($ssh))->not->toContain('pm2 start');
});

it('records the new live color as soon as traffic switches to it', function () {
    nodeServer();
    $app = nodeApp('blue');
    $deployment = Deployment::factory()->create(['application_id' => $app->id]);
    $context = DeploymentContext::for($deployment);
    $context->type = AppType::Node;
    $context->color = 'green';

    app(HealthCheckStage::class)->run($context);

    expect($app->fresh()->active_color)->toBe('green');
});

it('still rolls a php app back when the connection drops during its health check', function () {
    $previous = '/home/upentra/apps/shop/releases/01JOLDRELEASE00000000000000';
    $ssh = phpServer($previous)->failScriptsMatching('/http_code/');
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'shop', 'name' => 'shop']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toStartWith('Lost the connection to the server')
        ->and(scriptsRun($ssh))->toContain("release='{$previous}'");
});

it('records who deployed on the worker sync a laravel release triggers', function () {
    phpServer('');
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'shop', 'name' => 'shop']);
    $app->server->forceFill(['status' => ServerStatus::Ready])->save();
    $app->forceFill(['laravel_services' => ['queue' => true]])->save();
    $user = User::factory()->create();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual', $user);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed);
    $task = ServerTask::query()
        ->where('server_id', $app->server_id)
        ->where('name', 'Update queue workers')
        ->sole();
    expect($task->user_id)->toBe($user->id);
});

it('stops a Next.js app whose repository is not Next.js before installing or starting anything', function () {
    $package = base64_encode(json_encode(['dependencies' => ['react' => '19', 'vite' => '8'], 'scripts' => ['build' => 'vite build']]));
    $ssh = FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("package.json\nindex.html\nvite.config.ts\n")."\n::package:: {$package}\n", false));
    $app = Application::factory()->type(AppType::NextJs)->create(['slug' => 'kes', 'name' => 'kes']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toStartWith("This app is set to Next.js, but the repository doesn't depend on next. It looks like a React (static build) app")
        ->and(scriptsRun($ssh))->not->toContain('pm2 start')
        ->not->toContain('http_code');
});

it('shows the pm2 logs of a node release that never answers', function () {
    $ssh = nodeServer("Waiting for the app to start...\n::http:: 000\n", 1);
    $app = nodeApp();

    app(QueueDeployment::class)->handle($app, 'manual');

    expect(scriptsRun($ssh))->toContain("pm2 logs 'api-blue' --lines 40 --nostream --raw");
});
