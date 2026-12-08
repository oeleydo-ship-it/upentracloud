<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Services\NodeVersion;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Process;

/** A Node repo: pnpm lockfile, the given package.json, optionally an .nvmrc. */
function nodeRepoServer(array $package, ?string $nvmrc = null): FakeSshService
{
    $package = ['scripts' => ['start' => 'node server.js', ...($package['scripts'] ?? [])], ...array_diff_key($package, ['scripts' => 1])];
    $detect = '::files:: '.base64_encode("package.json\npnpm-lock.yaml\n")."\n"
        .'::package:: '.base64_encode((string) json_encode($package))."\n"
        .($nvmrc !== null ? '::nodeversion:: '.base64_encode($nvmrc)."\n" : '');

    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, $detect, false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

function nodeRepoApp(array $attributes = []): Application
{
    return Application::factory()->type(AppType::Node)->create(['slug' => 'forms', 'name' => 'forms', ...$attributes]);
}

/** The decoded body of every script that ran and contains $needle. */
function scriptsWith(FakeSshService $ssh, string $needle): array
{
    return collect($ssh->scripts)->pluck('script')->filter(fn (string $s) => str_contains($s, $needle))->values()->all();
}

it('works out the Node major a repository asks for', function (?string $file, ?string $engines, ?int $major) {
    $wanted = app(NodeVersion::class)->resolve($file, $engines !== null ? ['engines' => ['node' => $engines]] : []);

    expect($wanted['major'] ?? null)->toBe($major);
})->with([
    'formbricks' => [null, '>=26.0.0 <27', 26],
    'open-ended keeps the server node' => [null, '>=18', 22],
    'caret' => [null, '^20.11', 20],
    'x-range' => [null, '22.x', 22],
    'newer than the server' => [null, '>=23', 26],
    'or, LTS first' => [null, '18 || 20', 20],
    'tilde' => [null, '~24.1', 24],
    'narrow' => [null, '>=20.11 <20.12', 20],
    'spaced operator' => [null, '>= 24', 26],
    'hyphen' => [null, '20 - 21', 20],
    'any' => [null, '*', 22],
    'too new' => [null, '>=30', null],
    'unreadable' => [null, 'latest', null],
    'nvmrc wins' => ["v24.3.0\n", '>=26', 24],
    'nvmrc major' => ['26', null, 26],
    'nvmrc alias is not a pin' => ['lts/*', '>=26 <27', 26],
    'nothing said' => [null, null, null],
]);

it('says when the repository asks for a Node it cannot install', function () {
    expect(app(NodeVersion::class)->resolve(null, ['engines' => ['node' => '>=30']]))
        ->toBe(['major' => null, 'reason' => 'engines.node in package.json asks for ">=30"']);
});

it('installs and uses the Node major from engines.node for install, build and start', function () {
    $ssh = nodeRepoServer(['scripts' => ['build' => 'turbo run build', 'start' => 'node server.js'], 'engines' => ['node' => '>=26.0.0 <27']]);
    $app = nodeRepoApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed);
    foreach (['pnpm install --frozen-lockfile', 'run build', 'pm2 start'] as $step) {
        expect(scriptsWith($ssh, $step))->not->toBeEmpty()
            ->and(implode("\n", scriptsWith($ssh, $step)))->toContain("node_major='26'")->toContain('https://nodejs.org/dist/latest-v$node_major.x');
    }
    expect(DeploymentStage::query()->where('deployment_id', $deployment->id)->where('stage', 'cloning')->value('output'))
        ->toContain('Using Node 26, from engines.node in package.json.');
});

it('keeps the server Node when the repository is happy with it', function () {
    $ssh = nodeRepoServer(['scripts' => ['build' => 'vite build'], 'engines' => ['node' => '>=20']]);

    app(QueueDeployment::class)->handle(nodeRepoApp(), 'manual');

    expect(implode("\n", array_column($ssh->scripts, 'script')))->not->toContain('node_major=');
});

it('runs the build command from the settings instead of the build script', function () {
    $ssh = nodeRepoServer(['scripts' => ['build' => 'turbo run build']]);
    $app = nodeRepoApp(['build_command' => 'turbo run build --concurrency=1 --filter=@formbricks/web...']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed);
    $build = implode("\n", scriptsWith($ssh, 'build command from the app'));
    expect($build)->toContain("bash -eo pipefail -c 'turbo run build --concurrency=1 --filter=@formbricks/web...'")
        ->toContain('node_modules/.bin:$PATH')
        ->not->toContain("'pnpm' run build");
});

it('says a monorepo build ran out of memory and what to change', function () {
    // Turborepo exits 1 and keeps printing the other tasks after the killed one.
    $log = "@formbricks/survey-ui:build: Killed\n".str_repeat("@formbricks/web:build: compiling...\n", 600)
        ." ERROR  run failed: command  exited (137)\n";
    nodeRepoServer(['scripts' => ['build' => 'turbo run build']])->respondTo('/run build/', new CommandResult(1, $log, false));

    $deployment = app(QueueDeployment::class)->handle(nodeRepoApp(), 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toContain(DeploymentContext::OUT_OF_MEMORY)
        ->toContain('turbo run build --concurrency=1')
        ->toContain('resize the server');
});

it('recognises turborepo and pnpm reports of a killed task', function (string $output) {
    expect(DeploymentContext::killedForMemory(new CommandResult(1, $output, false)))->toBeTrue();
})->with([
    'turbo' => ['web#build: command (/srv/app) /usr/bin/pnpm run build exited (137)'],
    'signal' => ['ELIFECYCLE  Command failed with signal "SIGKILL".'],
]);

it('saves and clears the build command from the settings', function () {
    $app = nodeRepoApp();
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();
    $base = ['branch' => 'main', 'auto_deploy' => true, 'health_check_path' => '/', 'type' => 'node'];

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_command' => '  pnpm turbo run build --concurrency=1 '])->assertRedirect();
    expect($app->fresh()->build_command)->toBe('pnpm turbo run build --concurrency=1');

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_command' => ''])->assertRedirect();
    expect($app->fresh()->build_command)->toBeNull();

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_command' => str_repeat('x', 1001)])->assertSessionHasErrors('build_command');
});

it('renders the node scripts as valid bash with a Node major and a hostile build command', function (string $name) {
    $script = app(ScriptRenderer::class)->render("deploy.{$name}", [
        'appPath' => '/home/upentra/apps/forms', 'release' => '/home/upentra/apps/forms/releases/01J', 'packageManager' => 'pnpm',
        'slug' => 'forms', 'color' => 'blue', 'port' => 3001, 'nodeMajor' => 26,
        'buildCommand' => "x'; rm -rf / # \$(id) `whoami`\nnext",
    ]);
    $path = storage_path('framework/testing-'.uniqid().'.sh');
    file_put_contents($path, $script);

    try {
        $result = Process::run(['bash', '-n', $path]);
        expect($result->successful())->toBeTrue($result->errorOutput())
            ->and($script)->toContain("node_major='26'");
    } finally {
        @unlink($path);
    }

    if ($name === 'build-node') {
        expect($script)->toContain("-c 'x'\\''; rm -rf / # \$(id) `whoami`\nnext'");
    }
})->with(['install-node', 'build-node', 'activate-node']);

it('records the server OS, CPU and Node and package manager versions while cloning', function () {
    $facts = "::osversion:: 24.04\n::arch:: x86_64\n::servernode:: 22\n::pm:: ".base64_encode("pnpm 9.12.0\nyarn 1.22.22\n")."\n";
    $ssh = FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("package.json\npnpm-lock.yaml\n")."\n".'::package:: '.base64_encode('{"scripts":{"start":"node server.js","build":"next build"}}')."\n".$facts, false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
    $app = nodeRepoApp();

    app(QueueDeployment::class)->handle($app, 'manual');

    $server = $app->server->fresh();
    expect($server->os_version)->toBe('24.04')
        ->and($server->arch)->toBe('x86_64');
    $ssh->assertRanScriptContaining('::osversion::');
});

it('parses the server facts the detect step prints', function () {
    $output = "::osversion:: 22.04\n::arch:: aarch64\n::servernode:: 20\n::pm:: ".base64_encode("pnpm 9.12.0\nbun 1.1.30\n")."\n";

    expect(DeploymentContext::serverFacts($output))->toBe([
        'osVersion' => '22.04',
        'arch' => 'aarch64',
        'nodeMajor' => 20,
        'packageManagers' => ['pnpm' => '9.12.0', 'bun' => '1.1.30'],
    ]);
});

it('leaves server facts empty when the detect output lacks them', function () {
    expect(DeploymentContext::serverFacts("::files:: eA==\n"))->toBe([
        'osVersion' => null,
        'arch' => null,
        'nodeMajor' => null,
        'packageManagers' => [],
    ]);

    $ssh = nodeRepoServer(['scripts' => ['build' => 'next build']]);
    $app = nodeRepoApp();
    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed)
        ->and($app->server->fresh()->os_version)->toBeNull();
});
