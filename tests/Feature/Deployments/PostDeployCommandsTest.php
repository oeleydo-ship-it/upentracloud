<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\Stages\ActivateStage;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use Illuminate\Support\Facades\Process;

const POST_DEPLOY_HOSTILE = "x'; rm -rf / # \$(id) `whoami`\nnext";

/** A Laravel repo whose deploys succeed. */
function laravelPostDeployServer(): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

/** A Node repo (pnpm) whose deploys succeed. */
function nodePostDeployServer(): FakeSshService
{
    $package = ['scripts' => ['build' => 'vite build', 'start' => 'node server.js']];

    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("package.json\npnpm-lock.yaml\n")."\n"
            .'::package:: '.base64_encode((string) json_encode($package))."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

/** @return list<string> every script that ran, in order */
function postDeployScripts(FakeSshService $ssh): array
{
    return array_values(array_column($ssh->scripts, 'script'));
}

/** Index of the first script containing $needle, or null. */
function postDeployIndex(FakeSshService $ssh, string $needle): ?int
{
    foreach (postDeployScripts($ssh) as $i => $script) {
        if (str_contains($script, $needle)) {
            return $i;
        }
    }

    return null;
}

it('runs a Laravel app\'s post-deploy commands in the new release after migrations and before the switch', function () {
    $ssh = laravelPostDeployServer();
    $app = Application::factory()->type(AppType::Laravel)->create(['deploy_script' => "php artisan horizon:terminate\nphp artisan db:seed --force"]);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed);
    $activate = implode("\n", array_filter(postDeployScripts($ssh), fn (string $s) => str_contains($s, 'php artisan migrate --force')));
    expect($activate)->toContain("bash -eo pipefail -c 'php artisan horizon:terminate\nphp artisan db:seed --force'")
        ->and(strpos($activate, 'php artisan migrate --force'))->toBeLessThan(strpos($activate, 'horizon:terminate'))
        ->and(strpos($activate, 'horizon:terminate'))->toBeLessThan(strpos($activate, 'mv -Tf "$app/current.next" "$app/current"'))
        ->and($activate)->toContain("release='{$app->path()}/releases/{$deployment->ulid}'");
});

it('runs a Node app\'s post-deploy commands after the build and before the release starts', function () {
    $ssh = nodePostDeployServer();
    $app = Application::factory()->type(AppType::Node)->create(['slug' => 'forms', 'name' => 'forms', 'deploy_script' => 'npx prisma migrate deploy']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed);
    $post = postDeployIndex($ssh, "bash -eo pipefail -c 'npx prisma migrate deploy'");
    expect($post)->not->toBeNull()
        ->and(postDeployIndex($ssh, "'pnpm' run build"))->toBeLessThan($post)
        ->and($post)->toBeLessThan(postDeployIndex($ssh, 'pm2 start'));
    expect(postDeployScripts($ssh)[$post])->toContain("cd '{$app->path()}/releases/{$deployment->ulid}'")
        ->toContain('node_modules/.bin:$PATH')
        ->toContain('export NODE_ENV=production');
});

it('runs no post-deploy step when the app has none', function (AppType $type) {
    $ssh = $type === AppType::Laravel ? laravelPostDeployServer() : nodePostDeployServer();
    $app = Application::factory()->type($type)->create(['deploy_script' => null]);

    expect(app(QueueDeployment::class)->handle($app, 'manual')->fresh()->status)->toBe(DeploymentStatus::Completed)
        ->and(implode("\n", postDeployScripts($ssh)))->not->toContain('post-deploy commands');
})->with([AppType::Laravel, AppType::Node]);

it('fails the deploy with a clear reason and keeps traffic on the old release when the commands fail', function (AppType $type) {
    $ssh = ($type === AppType::Laravel ? laravelPostDeployServer() : nodePostDeployServer())
        ->respondTo('/post-deploy commands from the app/', new CommandResult(ActivateStage::POST_DEPLOY_EXIT, "The post-deploy commands exited with status 2.\n", false));
    $app = Application::factory()->type($type)->create(['deploy_script' => 'php artisan nope']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual')->fresh();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toBe(ActivateStage::POST_DEPLOY_FAILED)
        ->and($deployment->stages()->pluck('status', 'stage')->map->value->all())
        ->toMatchArray(['building' => 'done', 'deploying' => 'failed'])
        ->and(postDeployIndex($ssh, 'pm2 start'))->toBeNull()
        ->and(postDeployIndex($ssh, 'http_code'))->toBeNull();
})->with([AppType::Laravel, AppType::Node]);

it('keeps the generic reason when the Laravel switch fails for another cause', function () {
    laravelPostDeployServer()->respondTo('/php artisan migrate/', new CommandResult(1, "SQLSTATE[HY000]\n", false));
    $app = Application::factory()->type(AppType::Laravel)->create(['deploy_script' => 'php artisan horizon:terminate']);

    expect(app(QueueDeployment::class)->handle($app, 'manual')->fresh()->failure_reason)
        ->toBe("Couldn't switch to the new release. See the Deploying output.");
});

it('skips the post-deploy commands on a rollback', function (AppType $type) {
    $ssh = $type === AppType::Laravel ? laravelPostDeployServer() : nodePostDeployServer();
    $app = Application::factory()->type($type)->create(['deploy_script' => 'php artisan horizon:terminate']);
    $old = Deployment::factory()->create(['application_id' => $app->id, 'commit_sha' => 'aaaaaaa', 'commit_message' => 'Old']);
    $old->forceFill(['status' => DeploymentStatus::Completed, 'release_path' => $app->path().'/releases/'.$old->ulid, 'finished_at' => now()])->save();

    $rollback = app(QueueDeployment::class)->handle($app, 'rollback', null, 'aaaaaaa', 'Old', rollbackOf: $old);

    expect($rollback->fresh()->status)->toBe(DeploymentStatus::Completed)
        // The deploy itself restarts Horizon when it is installed; the app's own command must not run.
        ->and(implode("\n", postDeployScripts($ssh)))->not->toContain("-c 'php artisan horizon:terminate'");
})->with([AppType::Laravel, AppType::Node]);

it('renders the post-deploy scripts as valid bash that quotes hostile commands', function (string $name) {
    $script = app(ScriptRenderer::class)->render("deploy.{$name}", [
        'appPath' => '/home/upentra/apps/shop', 'release' => '/home/upentra/apps/shop/releases/01J', 'reloadFpm' => true,
        'nodeMajor' => 26, 'postDeploy' => POST_DEPLOY_HOSTILE, 'postDeployExit' => ActivateStage::POST_DEPLOY_EXIT,
    ]);
    $path = storage_path('framework/testing-'.uniqid().'.sh');
    file_put_contents($path, $script);

    try {
        $result = Process::run(['bash', '-n', $path]);
        expect($result->successful())->toBeTrue($result->errorOutput());
    } finally {
        @unlink($path);
    }

    expect($script)->toContain("bash -eo pipefail -c 'x'\''; rm -rf / # \$(id) `whoami`\nnext'")
        ->toContain('exit '.ActivateStage::POST_DEPLOY_EXIT);
})->with(['post-deploy', 'activate-laravel']);

it('exits non-zero from the post-deploy step when the commands fail', function () {
    $script = app(ScriptRenderer::class)->render('deploy.post-deploy', ['release' => '.', 'postDeploy' => "true\nexit 3", 'postDeployExit' => 86]);
    // Run just the post-deploy part: the Node setup needs a server.
    $part = substr($script, strpos($script, 'post_deploy_status=0'));
    $path = storage_path('framework/testing-'.uniqid().'.sh');
    file_put_contents($path, "set -euo pipefail\n".$part);

    try {
        $result = Process::run(['bash', $path]);
        expect($result->exitCode())->toBe(86)
            ->and($result->errorOutput())->toContain('exited with status 3');
    } finally {
        @unlink($path);
    }
});
