<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Pipeline\PipelineFactory;
use App\Domains\Deployments\Pipeline\Stages\ActivateStage;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Jobs\InstallDocker;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/** A Go or Rust repository: the given top-level files, no package.json. */
function compiledRepoServer(array $files, string $health = "::http:: 200\n", int $healthExit = 0): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Ship\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode(implode("\n", $files)."\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult($healthExit, $health, false));
}

function compiledApp(AppType $type, array $attributes = []): Application
{
    return Application::factory()->type($type)->create(['slug' => 'svc', 'name' => 'svc', 'health_check_path' => '/healthz', ...$attributes]);
}

function compiledScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

function compiledScript(string $name, array $data): string
{
    return app(ScriptRenderer::class)->render("deploy.{$name}", $data);
}

function compiledBashAccepts(string $script): void
{
    $path = storage_path('framework/testing-'.uniqid().'.sh');
    file_put_contents($path, $script);

    try {
        $result = Process::run(['bash', '-n', $path]);
        expect($result->successful())->toBeTrue($result->errorOutput());
    } finally {
        @unlink($path);
    }
}

function compiledData(array $overrides = []): array
{
    return [
        'appPath' => '/home/upentra/apps/svc',
        'release' => '/home/upentra/apps/svc/releases/01JDEPLOY',
        'slug' => 'svc',
        'color' => 'blue',
        'port' => 3100,
        'toolchain' => 'go',
        'buildCommand' => null,
        'startCommand' => null,
        ...$overrides,
    ];
}

it('offers Rust and Go as proxied app types with their own toolchain', function (AppType $type, string $value, string $label, string $toolchain) {
    expect($type->value)->toBe($value)
        ->and($type->label())->toBe($label)
        ->and($type->isProxied())->toBeTrue()
        ->and($type->needsPorts())->toBeTrue()
        ->and($type->isCompiled())->toBeTrue()
        ->and($type->usesNode())->toBeFalse()
        ->and($type->toolchain())->toBe($toolchain);
})->with([
    'rust' => [AppType::Rust, 'rust', 'Rust', 'rust'],
    'go' => [AppType::Go, 'go', 'Go', 'go'],
]);

it('keeps the toolchain off the other types', function () {
    foreach ([AppType::Node, AppType::NextJs, AppType::Laravel, AppType::Docker, AppType::Static] as $type) {
        expect($type->isCompiled())->toBeFalse()->and($type->toolchain())->toBeNull();
    }
});

it('detects Rust and Go repositories', function (array $files, ?array $package, AppType $expected) {
    expect((new ProjectDetector)->detect($files, $package))->toBe($expected);
})->with([
    'cargo' => [['Cargo.toml', 'Cargo.lock', 'src'], null, AppType::Rust],
    'go module' => [['go.mod', 'go.sum', 'main.go'], null, AppType::Go],
    'go with a front end' => [['go.mod', 'package.json', 'web'], ['scripts' => ['build' => 'vite build', 'start' => 'vite']], AppType::Go],
    'a Dockerfile still wins' => [['Dockerfile', 'go.mod'], null, AppType::Docker],
]);

it('stops a Rust or Go app whose repository has no manifest, unless it builds with Docker', function (AppType $type, string $manifest) {
    $detector = new ProjectDetector;
    $reason = $detector->mismatch($type, ['package.json'], ['scripts' => ['start' => 'node index.js']]);

    expect($reason)->toContain("This app is set to {$type->label()}, but the repository has no {$manifest}.")
        ->toContain('It looks like a Node.js app')
        ->and($detector->mismatch($type, ['package.json'], null, buildsWithDocker: true))->toBeNull();
})->with([
    'rust' => [AppType::Rust, 'Cargo.toml'],
    'go' => [AppType::Go, 'go.mod'],
]);

it('runs every stage for Rust and Go apps', function (AppType $type) {
    expect(app(PipelineFactory::class)->runsFor($type))->each->toBeTrue();
})->with([AppType::Rust, AppType::Go]);

it('deploys a Go app: toolchain, modules, build, pm2 on the color port, health check, then nginx', function () {
    $ssh = compiledRepoServer(['go.mod', 'go.sum', 'main.go']);
    $app = compiledApp(AppType::Go);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed, (string) $deployment->fresh()->failure_reason)
        ->and($app->fresh()->active_color)->toBe('blue')
        ->and($app->fresh()->detected_type)->toBe(AppType::Go);

    $all = compiledScripts($ssh);
    expect($all)->toContain('/usr/local/go/bin/go')
        ->toContain('go mod download')
        ->toContain('go install -trimpath ./...')
        ->toContain("pm2 start '/home/upentra/apps/svc/releases/{$deployment->ulid}/.upentra/app' --name 'svc-blue'")
        ->toContain("PORT='{$app->port_blue}'")
        ->toContain("'http://127.0.0.1:{$app->port_blue}/healthz'")
        ->toContain("'server 127.0.0.1:{$app->port_blue};'")
        ->toContain('proxy_pass http://upentra_svc;')
        ->not->toContain('npm ci')
        ->not->toContain('run build');
    expect(strpos($all, 'go mod download'))->toBeLessThan(strpos($all, 'go install'))
        ->and(strpos($all, 'go install'))->toBeLessThan(strpos($all, 'pm2 start'))
        ->and(strpos($all, 'http_code'))->toBeLessThan(strpos($all, "'server 127.0.0.1:"));
});

it('deploys a Rust app with cargo, sharing the target folder between releases', function () {
    $ssh = compiledRepoServer(['Cargo.toml', 'Cargo.lock', 'src']);
    $app = compiledApp(AppType::Auto);
    $app->forceFill(['port_blue' => 3200, 'port_green' => 3201])->save();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed, (string) $deployment->fresh()->failure_reason)
        ->and($app->fresh()->detected_type)->toBe(AppType::Rust);

    $all = compiledScripts($ssh);
    expect($all)->toContain('rustup-init')
        ->toContain('cargo fetch')
        ->toContain('locked=(--locked)')
        ->toContain('cargo build --release "${locked[@]}"')
        ->toContain('cargo metadata --no-deps --format-version 1')
        ->toContain("CARGO_TARGET_DIR='/home/upentra/apps/svc/shared/cargo-target'")
        // The shared target folder changes on the next build: the release keeps its own copy.
        ->toContain('cp "$CARGO_TARGET_DIR/release/$bin" ".upentra/bin/$bin"')
        ->toContain("--name 'svc-blue'")
        ->toContain("PORT='3200'");
});

it('stops the new color and keeps the old one serving when a Go release fails its health check', function () {
    $ssh = compiledRepoServer(['go.mod', 'main.go'], "::http:: 502\n::http:: 502\n::http:: 502\n", 1);
    $app = compiledApp(AppType::Go);
    $app->forceFill(['active_color' => 'blue'])->save();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($app->fresh()->active_color)->toBe('blue')
        ->and(compiledScripts($ssh))->toMatch("/name='svc-green'\npm2 delete/")
        ->toContain("pm2 logs 'svc-green'");
});

it('installs the toolchain on demand when the server was provisioned without it', function (string $toolchain, array $expected) {
    $script = compiledScript('install-compiled', compiledData(['toolchain' => $toolchain]));

    foreach ($expected as $needle) {
        expect($script)->toContain($needle);
    }
    compiledBashAccepts($script);
})->with([
    'go: checksum-checked from go.dev' => ['go', ['https://go.dev/dl/?mode=json', 'sha256sum -c', 'GOTOOLCHAIN=auto', 'go mod download']],
    'rust: checksum-checked rustup' => ['rust', ['static.rust-lang.org/rustup/dist', '--profile minimal', 'rustup toolchain install', 'cargo fetch', 'build-essential']],
]);

it('renders the Rust and Go scripts as valid strict bash, hostile commands included', function (string $name, string $toolchain) {
    $hostile = "x'; rm -rf / # \$(id) `whoami`\nnext";
    $script = compiledScript($name, compiledData(['toolchain' => $toolchain, 'buildCommand' => $hostile, 'startCommand' => $hostile, 'postDeploy' => $hostile, 'postDeployExit' => 86]));

    expect($script)->toStartWith("#!/usr/bin/env bash\nset -euo pipefail\n")
        ->not->toContain('set -x');
    compiledBashAccepts($script);
})->with([
    ['install-compiled', 'go'], ['install-compiled', 'rust'],
    ['build-compiled', 'go'], ['build-compiled', 'rust'],
    ['activate-binary', 'go'], ['activate-binary', 'rust'],
    ['post-deploy', 'go'], ['post-deploy', 'rust'],
]);

it('runs the app\'s own build command and picks the single binary it leaves', function () {
    $script = compiledScript('build-compiled', compiledData(['buildCommand' => 'go build -o .upentra/bin/api ./cmd/api']));

    expect($script)->toContain("bash -eo pipefail -c 'go build -o .upentra/bin/api ./cmd/api'")
        ->not->toContain('go install -trimpath')
        ->toContain('ln -sfn "bin/')
        ->toContain('Set a Start command');
});

it('starts the start command from the settings instead of the built binary', function () {
    $script = compiledScript('activate-binary', compiledData(['startCommand' => './.upentra/bin/api --http :$PORT']));

    expect($script)->toContain("pm2 start bash --name 'svc-blue'")
        ->toContain("-- -c 'exec ./.upentra/bin/api --http :\$PORT'")
        ->toContain('.env.json');
});

it('installs Go, Rust and the C build tools when provisioning a server', function () {
    $script = app(ScriptRenderer::class)->render('provision', ['serverName' => 'web-1', 'publicKey' => 'ssh-ed25519 AAAA x']);

    expect($script)->toContain('build-essential')
        ->toContain('pkg-config')
        ->toContain('libssl-dev')
        ->toContain("echo '::step:: toolchains'")
        ->toContain('go_root=/usr/local/go')
        ->toContain('rustup-init')
        ->toContain('sudo -u upentra -H bash');
    // The Rust toolchain belongs to the deploy user, so it is installed after the user exists.
    expect(strpos($script, "'::step:: user'"))->toBeLessThan(strpos($script, "'::step:: toolchains'"));
    compiledBashAccepts($script);
});

it('saves and clears the start command from the settings', function () {
    $app = compiledApp(AppType::Go);
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();
    $base = ['branch' => 'main', 'auto_deploy' => true, 'health_check_path' => '/', 'type' => 'go'];

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'start_command' => '  ./.upentra/bin/api serve '])->assertRedirect();
    expect($app->fresh()->start_command)->toBe('./.upentra/bin/api serve');

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'start_command' => ''])->assertRedirect();
    expect($app->fresh()->start_command)->toBeNull();

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'start_command' => str_repeat('x', 1001)])->assertSessionHasErrors('start_command');
});

it('creates Rust and Go apps with blue/green ports', function (string $type) {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->post('/apps', [
        'name' => 'svc', 'server' => $server->ulid, 'type' => $type,
        'repository_url' => 'https://github.com/acme/svc.git', 'branch' => 'main',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $app = Application::withoutTeamScope()->sole();
    expect($app->type)->toBe(AppType::from($type))
        ->and($app->port_blue)->toBeGreaterThanOrEqual(3000)
        ->and($app->port_green)->toBe($app->port_blue + 1);
})->with(['rust', 'go']);

it('lists Rust and Go on the create page', function () {
    $owner = User::factory()->withPersonalTeam()->create();

    $this->actingAs($owner)->get('/apps/create')->assertInertia(fn ($page) => $page
        ->where('types', fn ($types) => collect($types)->pluck('value')->intersect(['rust', 'go'])->count() === 2)
        ->etc());
});

it('builds a Go service from its Dockerfile and runs it as a container on the color port', function () {
    $ssh = compiledRepoServer(['go.mod', 'services']);
    $app = compiledApp(AppType::Go, ['build_with' => 'docker', 'dockerfile_path' => 'services/api/Dockerfile', 'container_port' => 8080]);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Completed, (string) $deployment->fresh()->failure_reason)
        ->and($app->fresh()->active_color)->toBe('blue');

    $all = compiledScripts($ssh);
    expect($all)->toContain("dockerfile='services/api/Dockerfile'")
        ->toContain('docker build -f "$dockerfile" -t "upentra/$name:latest" "$(dirname "$dockerfile")"')
        ->toContain("container_port='8080'")
        ->toContain('-e PORT="$container_port" -p "127.0.0.1:$port:$container_port"')
        ->toContain("'http://127.0.0.1:{$app->port_blue}/healthz'")
        ->toContain("'server 127.0.0.1:{$app->port_blue};'")
        // No toolchain on the server, no pm2: Docker builds and runs it.
        ->not->toContain('go mod download')
        ->not->toContain('go install')
        ->not->toContain('pm2 start');
});

it('builds a Rust service from its Dockerfile and stops the old container after the switch', function () {
    $ssh = compiledRepoServer(['Cargo.toml', 'Dockerfile']);
    $app = compiledApp(AppType::Rust, ['build_with' => 'docker']);
    $app->forceFill(['active_color' => 'blue'])->save();

    app(QueueDeployment::class)->handle($app, 'manual');

    $all = compiledScripts($ssh);
    expect($app->fresh()->active_color)->toBe('green')
        ->and($all)->toContain("dockerfile='Dockerfile'")
        ->toContain("container_port='3000'")
        ->not->toContain('cargo build')
        ->toContain('docker rm -f "$name"');
});

it('says so when Docker is missing or the Dockerfile is not where the settings point', function (int $exit, string $reason) {
    compiledRepoServer(['go.mod'])->respondTo('/docker build -f/', new CommandResult($exit, '', false));
    $app = compiledApp(AppType::Go, ['build_with' => 'docker', 'dockerfile_path' => 'api/Dockerfile']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe($reason);
})->with([
    'no docker' => [ActivateStage::DOCKER_MISSING_EXIT, ActivateStage::DOCKER_MISSING],
    'no dockerfile' => [ActivateStage::DOCKERFILE_MISSING_EXIT, "There's no api/Dockerfile in the repository. Set the Dockerfile path in the app's Settings, then deploy again."],
]);

it('saves the Docker build settings and refuses a Dockerfile outside the repository', function () {
    $app = compiledApp(AppType::Rust);
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();
    $base = ['branch' => 'main', 'auto_deploy' => true, 'health_check_path' => '/', 'type' => 'rust'];

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_with' => 'docker', 'dockerfile_path' => ' worker/Dockerfile ', 'container_port' => 8080])->assertRedirect();
    expect($app->fresh())->build_with->toBe('docker')->dockerfile_path->toBe('worker/Dockerfile')->container_port->toBe(8080)
        ->and($app->fresh()->runsInDocker())->toBeTrue();

    foreach (['../Dockerfile', 'a/../../Dockerfile', '/etc/Dockerfile', 'x; reboot'] as $bad) {
        $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'dockerfile_path' => $bad])->assertSessionHasErrors('dockerfile_path');
    }
    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_with' => 'podman'])->assertSessionHasErrors('build_with');
    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'container_port' => 70000])->assertSessionHasErrors('container_port');

    $this->actingAs($owner)->patch("/apps/{$app->ulid}", [...$base, 'build_with' => 'toolchain'])->assertRedirect();
    expect($app->fresh()->runsInDocker())->toBeFalse();
});

it('renders the Docker activate script as valid bash with a hostile Dockerfile path', function () {
    $script = compiledScript('activate-docker', compiledData(['dockerfile' => "x'; rm -rf / # \$(id)", 'containerPort' => 8080]));

    expect($script)->toContain("dockerfile='x'\\''; rm -rf / # \$(id)'")
        ->toContain('exit 87');
    compiledBashAccepts($script);
});

it('installs Docker Engine on a server without it as a server task', function () {
    Queue::fake();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->postJson(route('servers.tools.docker.install', ['server' => $server->ulid]))
        ->assertOk()->assertJsonPath('queued', true);

    Queue::assertPushed(InstallDocker::class, fn (InstallDocker $job) => $job->serverId === $server->id);

    $script = app(ScriptRenderer::class)->render('servers.install-docker');
    expect($script)->toContain('docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin')
        ->toContain('systemctl enable --now docker')
        ->toContain('usermod -aG docker upentra');
    compiledBashAccepts($script);
});
