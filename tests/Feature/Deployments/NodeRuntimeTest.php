<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Provisioning\ScriptRenderer;
use Illuminate\Support\Facades\Process;

function nodeRuntimeScript(string $name, array $data = []): string
{
    return app(ScriptRenderer::class)->render("deploy.{$name}", [
        'appPath' => '/home/upentra/apps/shop',
        'release' => '/home/upentra/apps/shop/releases/01JDEPLOY',
        'slug' => 'shop',
        'color' => 'green',
        'port' => 3001,
        'packageManager' => 'pnpm',
        ...$data,
    ]);
}

it('writes every environment value as JSON, even ones the dotenv file cannot hold', function () {
    $app = Application::factory()->type(AppType::Node)->create();
    $env = $app->production();
    $env->variables()->create(['key' => 'QUOTES', 'value' => "a'b`c\"d"]);
    $env->variables()->create(['key' => 'MULTI', 'value' => "line1\nline2"]);

    $files = app(EnvRenderer::class)->formats($app);

    expect(EnvRenderer::FORMATS['json'])->toBe('.env.json')
        ->and(json_decode($files['json'], true))->toBe(['MULTI' => "line1\nline2", 'QUOTES' => "a'b`c\"d"])
        ->and(EnvRenderer::unwritable($app, 'json'))->toBe([]);
});

it('writes an empty JSON object when there are no variables', function () {
    $app = Application::factory()->type(AppType::Node)->create();

    expect(app(EnvRenderer::class)->formats($app)['json'])->toBe('{}');
});

it('starts a node app with its environment variables, not only PORT and NODE_ENV', function () {
    $script = nodeRuntimeScript('activate-node');

    // pm2 never reads .env: plain Node servers that don't load dotenv themselves got no variables.
    expect($script)->toContain("'/home/upentra/apps/shop/shared/.env.json' pm2 start 'pnpm' --name 'shop-green'")
        ->toContain("PORT='3001'");
});

it('passes the app environment to the started process, with PORT and PATH kept', function () {
    $node = Process::run(['node', '-v']);
    if (! $node->successful()) {
        $this->markTestSkipped('node is not installed.');
    }

    $dir = storage_path('framework/testing-env-'.uniqid());
    mkdir($dir);
    file_put_contents("{$dir}/.env.json", json_encode(['SECRET' => "a'b`c\"d\$HOME", 'PORT' => '9999', 'PATH' => '/nowhere']));
    file_put_contents("{$dir}/probe.js", 'process.stdout.write(JSON.stringify({s: process.env.SECRET, p: process.env.PORT, path: process.env.PATH === "/nowhere"}))');

    try {
        $js = app(ScriptRenderer::class)->appEnvLoader();
        $result = Process::env(['PORT' => '3001'])->run(['node', '-e', $js, '--', "{$dir}/.env.json", 'node', "{$dir}/probe.js"]);
        $missing = Process::env(['PORT' => '3001'])->run(['node', '-e', $js, '--', "{$dir}/absent.json", 'node', "{$dir}/probe.js"]);
    } finally {
        @unlink("{$dir}/.env.json");
        @unlink("{$dir}/probe.js");
        @rmdir($dir);
    }

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(json_decode($result->output(), true))->toBe(['s' => "a'b`c\"d\$HOME", 'p' => '3001', 'path' => false])
        ->and($missing->successful())->toBeTrue($missing->errorOutput())
        ->and(json_decode($missing->output(), true))->toBe(['p' => '3001', 'path' => false]);
});

it('makes pm2 bring apps back after a reboot', function () {
    $activate = nodeRuntimeScript('activate-node');
    $provision = app(ScriptRenderer::class)->render('provision', ['serverName' => 'web-1', 'publicKey' => 'ssh-ed25519 AAAA x']);

    // Without a startup unit, a rebooted server never resurrects the saved pm2 list.
    expect($provision)->toContain('pm2 startup systemd -u upentra --hp /home/upentra')
        ->and($activate)->toContain('pm2-upentra')
        ->toContain('startup systemd -u upentra --hp /home/upentra');
    // The unit is made with the system Node on the PATH, before a repository's own Node is used.
    expect(strpos($activate, 'startup systemd'))->toBeLessThan(strpos($activate, 'pm2 start'));
});

it('starts a node app with the start command from the settings', function () {
    $script = nodeRuntimeScript('activate-node', ['startCommand' => 'node dist/server.js --port $PORT']);

    expect($script)->toContain("pm2 start bash --name 'shop-green'")
        ->toContain("-- -c 'exec node dist/server.js --port \$PORT'")
        ->not->toContain('-- run start');

    $path = storage_path('framework/testing-'.uniqid().'.sh');
    file_put_contents($path, $script);
    try {
        expect(Process::run(['bash', '-n', $path])->successful())->toBeTrue();
    } finally {
        @unlink($path);
    }
});

it('lets a node app without a start script deploy when it has a start command', function () {
    $detector = new ProjectDetector;
    $package = ['scripts' => ['build' => 'tsc']];

    expect($detector->mismatch(AppType::Node, ['package.json'], $package))->toContain('no "start" script')
        ->and($detector->mismatch(AppType::Node, ['package.json'], $package, hasStartCommand: true))->toBeNull();
});
