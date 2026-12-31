<?php

declare(strict_types=1);

use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Provisioning\ScriptRenderer;
use Illuminate\Support\Facades\Process;

const DEPLOY_HOSTILE = "x'; rm -rf / # \$(id) `whoami`\nUPENTRA\nnext";

function deployScript(string $name, array $data = []): string
{
    return app(ScriptRenderer::class)->render("deploy.{$name}", $data);
}

function bashAccepts(string $script): void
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

function deployData(): array
{
    return [
        'appPath' => '/home/upentra/apps/shop',
        'release' => '/home/upentra/apps/shop/releases/01JDEPLOY',
        'repositoryUrl' => 'git@github.com:acme/shop.git',
        'branch' => 'main',
        'commitSha' => null,
        'keyFile' => '/home/upentra/apps/shop/.deploy_key',
        'packageManager' => 'pnpm',
        'slug' => 'shop',
        'color' => 'green',
        'port' => 3001,
        'webDirectory' => 'dist',
        'url' => 'http://127.0.0.1:3001/',
        'hostHeader' => null,
        'reloadFpm' => true,
        'stopMode' => 'node',
        'keepReleases' => ['01JA', '01JB'],
        'envUploads' => ['.env' => '/root/.upentra/uploads/01JDEPLOY.env'],
        'keyUpload' => '/root/.upentra/uploads/01JDEPLOY.key',
        'upstreamPort' => 3001,
    ];
}

it('renders every deploy script as valid strict bash', function (string $name) {
    $script = deployScript($name, deployData());

    expect($script)->toStartWith("#!/usr/bin/env bash\nset -euo pipefail\n");
    bashAccepts($script);
})->with(['prepare', 'clone', 'detect', 'install-laravel', 'install-node', 'build-node', 'activate-laravel',
    'activate-static', 'activate-node', 'activate-docker', 'switch-upstream', 'health-check', 'cleanup', 'rollback', 'stop-color', 'install-site']);

it('retries transient registry failures and explains permanent ones', function (string $error, string $message, int $pulls) {
    $script = deployScript('activate-template', ['project' => 'sample', 'release' => '.']);
    $stub = <<<'BASH'
    sleep() { :; }
    docker() {
        case "$4" in
            config) return 0 ;;
            pull) echo pull >&2; echo "$REGISTRY_ERROR" >&2; return 1 ;;
            *) echo 'unexpected command' >&2; return 1 ;;
        esac
    }
    BASH;
    $result = Process::env(['REGISTRY_ERROR' => $error])->input($stub."\n".$script)->run(['bash', '-s']);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)->not->toContain('unexpected command')
        ->and(substr_count($result->errorOutput(), "pull\n"))->toBe($pulls);
})->with([
    ['Unauthorized', 'registry refused access', 1],
    ['manifest unknown', 'image tag or server architecture', 1],
    ['no matching manifest for linux/arm64', 'image tag or server architecture', 1],
    ['connection reset by peer', 'after 5 tries', 5],
]);

it('keeps hostile repository urls and branches as single arguments', function () {
    $script = deployScript('clone', [...deployData(), 'repositoryUrl' => DEPLOY_HOSTILE, 'branch' => DEPLOY_HOSTILE, 'commitSha' => DEPLOY_HOSTILE]);

    // Deployment scripts always run under Bash, including when the panel runs on Windows.
    $quoted = "'x'\\''".substr(DEPLOY_HOSTILE, 2)."'";
    expect($script)->toContain($quoted)
        ->toContain('git clone --depth 50 --branch '.$quoted.' -- '.$quoted)
        ->toContain('echo "::sha:: ')
        ->toContain('echo "::message:: ')
        ->toContain('StrictHostKeyChecking=accept-new');
    bashAccepts($script);
});

it('runs the laravel commands exactly', function () {
    $install = deployScript('install-laravel', deployData());
    $activate = deployScript('activate-laravel', deployData());

    expect($install)->toContain("PHP_BIN='php8.4'", 'COMPOSER_BIN=$(command -v composer)')
        ->toContain('"$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction');
    expect($activate)->toContain("PHP_BIN='php8.4'", "FPM_SERVICE='php8.4-fpm'", 'sudo systemctl reload "$FPM_SERVICE"');
    foreach (['"$PHP_BIN" artisan optimize', '"$PHP_BIN" artisan migrate --force', '"$PHP_BIN" artisan storage:link', '"$PHP_BIN" artisan queue:restart'] as $command) {
        expect($activate)->toContain($command);
    }
    expect(strpos($activate, '"$PHP_BIN" artisan migrate --force'))->toBeLessThan(strpos($activate, 'mv -Tf'));
});

it('picks the install command from the package manager', function (string $pm, string $command) {
    expect(deployScript('install-node', [...deployData(), 'packageManager' => $pm]))->toContain($command);
})->with([
    ['pnpm', 'pnpm install --frozen-lockfile'],
    ['yarn', 'yarn install --frozen-lockfile'],
    ['bun', 'bun install --frozen-lockfile'],
    ['npm', 'npm ci'],
]);

it('never prints the env file or the deploy key', function (string $name) {
    $script = deployScript($name, deployData());

    expect($script)->not->toMatch('/\b(cat|head|tail|less|more)\b[^\n]*(\.env|deploy_key|envUpload|keyUpload|\.key)/')
        ->not->toContain('set -x');
})->with(['prepare', 'clone', 'install-laravel', 'install-node', 'build-node', 'activate-laravel', 'activate-node', 'activate-docker']);

it('installs uploaded secrets with owner-only permissions and removes the upload', function () {
    $script = deployScript('prepare', deployData());

    expect($script)->toContain('install -o upentra -g upentra -m 600 \'/root/.upentra/uploads/01JDEPLOY.env\' \'/home/upentra/apps/shop/shared/.env\'')
        ->toContain('install -o upentra -g upentra -m 600 \'/root/.upentra/uploads/01JDEPLOY.key\' \'/home/upentra/apps/shop/.deploy_key\'')
        ->toContain('rm -f \'/root/.upentra/uploads/01JDEPLOY.env\'');
});

it('swaps releases atomically and reports the previous one', function (string $name) {
    $script = deployScript($name, deployData());

    expect($script)->toContain('ln -sfn')->toContain('mv -Tf')->toContain('::previous::');
})->with(['activate-laravel', 'activate-static']);

it('starts node apps under pm2 on the color port', function () {
    $script = deployScript('activate-node', deployData());

    expect($script)->toContain("pm2 start 'pnpm' --name 'shop-green'")->toContain("PORT='3001'");
});

it('checks nginx before reloading a new upstream and restores the old one on failure', function () {
    $script = deployScript('switch-upstream', deployData());

    expect($script)->toContain('server 127.0.0.1:3001;')->toContain('sudo nginx -t')->toContain('sudo systemctl reload nginx');
});

it('runs a wrapped script as the upentra user without using stdin', function () {
    $inner = deployScript('detect', deployData());
    $wrapped = app(ScriptRenderer::class)->renderAsUser('deploy.detect', deployData());

    expect($wrapped)->toContain('sudo -u upentra -H bash "$script" </dev/null')
        ->toContain(base64_encode($inner))
        ->not->toContain('UPENTRA_EOF');
    bashAccepts($wrapped);
});

it('renders nginx sites for php, static and proxied apps', function () {
    $php = NginxSite::render(['slug' => 'shop', 'mode' => 'php', 'serverNames' => ['shop-abc123.upentra.app', 'shop.com'], 'webDirectory' => 'public']);
    $static = NginxSite::render(['slug' => 'web', 'mode' => 'static', 'serverNames' => ['web.com'], 'webDirectory' => 'dist', 'spa' => true]);
    $proxy = NginxSite::render(['slug' => 'api', 'mode' => 'proxy', 'serverNames' => ['api.com']]);

    expect($php)->toContain('server_name shop-abc123.upentra.app shop.com;')
        ->toContain('root /home/upentra/apps/shop/current/public;')
        ->toContain('fastcgi_pass unix:/run/php/php8.4-fpm.sock;')
        ->toContain('location ^~ /.well-known/acme-challenge/');
    expect($static)->toContain('root /home/upentra/apps/web/current/dist;')->toContain('try_files $uri $uri/ /index.html;');
    expect($proxy)->toContain('proxy_pass http://upentra_api;')
        ->toContain('proxy_set_header Upgrade $http_upgrade;')
        ->toContain('include /etc/nginx/upentra/api.upstream;');
});

it('refuses values that could break out of an nginx directive', function (array $site) {
    NginxSite::render(['slug' => 'shop', 'mode' => 'php', 'serverNames' => ['shop.com'], 'webDirectory' => 'public', ...$site]);
})->throws(InvalidArgumentException::class)->with([
    'hostname with semicolon' => [['serverNames' => ['shop.com; include /etc/passwd']]],
    'hostname with space' => [['serverNames' => ['a.com b.com']]],
    'web directory traversal' => [['webDirectory' => '../../etc']],
    'web directory with brace' => [['webDirectory' => 'dist}']],
    'slug with slash' => [['slug' => 'a/b']],
]);

it('serves a static site from the repository root', function () {
    $conf = NginxSite::render(['slug' => 'web', 'mode' => 'static', 'serverNames' => ['web.com'], 'webDirectory' => '.']);

    expect($conf)->toContain('root /home/upentra/apps/web/current;');
});

it('lets nginx and php-fpm reach the apps folder', function () {
    expect(deployScript('prepare', deployData()))
        ->toContain('chmod 711 /home/upentra')
        ->toContain('install -d -o upentra -g upentra -m 755 /home/upentra/apps');
    expect(app(ScriptRenderer::class)->render('provision', ['serverName' => 'web-1', 'publicKey' => 'ssh-ed25519 AAAA x']))
        ->toContain('chmod 711 /home/upentra');
});

it('renders the marketplace scripts as valid strict bash', function (string $name) {
    $script = deployScript($name, [...deployData(), 'compose' => "services:\n  web:\n    image: x:1\n", 'timeout' => 300, 'project' => 'shop-app', 'certificates' => ['a.example.com']]);

    expect($script)->toStartWith("#!/usr/bin/env bash\nset -euo pipefail\n");
    bashAccepts($script);
})->with(['write-compose', 'activate-template', 'wait-ready', 'remove-app']);

it('lets php-fpm (www-data) write Laravel storage and the bootstrap cache', function () {
    $install = deployScript('install-laravel', deployData());
    $activate = deployScript('activate-laravel', deployData());

    expect($install)->toContain("umask 002\n")
        ->toContain('chgrp -R www-data "$app/shared/storage" "$release/bootstrap/cache"')
        ->toContain('chmod -R g+rwX "$app/shared/storage" "$release/bootstrap/cache"')
        ->toContain('find "$app/shared/storage" "$release/bootstrap/cache" -type d -exec chmod g+s {} +')
        ->and(strpos($activate, 'umask 002'))->toBeLessThan(strpos($activate, '"$PHP_BIN" artisan optimize'));
});

it('gives each app type the env file format it can read', function () {
    $data = [...deployData(), 'envUploads' => ['.env' => '/root/.upentra/uploads/01J.env', '.env.node' => '/root/.upentra/uploads/01J.env.node']];

    expect(deployScript('prepare', $data))
        ->toContain("install -o upentra -g upentra -m 600 '/root/.upentra/uploads/01J.env' '/home/upentra/apps/shop/shared/.env'")
        ->toContain("install -o upentra -g upentra -m 600 '/root/.upentra/uploads/01J.env.node' '/home/upentra/apps/shop/shared/.env.node'")
        ->and(deployScript('install-node', deployData()))->toContain("ln -sfn '/home/upentra/apps/shop/shared/.env.node' .env")
        ->and(deployScript('activate-docker', deployData()))
        ->toContain("--env-file '/home/upentra/apps/shop/shared/.env.docker'")
        ->toContain("docker compose -p \"\$name\" --env-file '/home/upentra/apps/shop/shared/.env.compose' up -d --build --remove-orphans");
});

it('refuses compose files that publish a fixed host port instead of ${PORT}', function () {
    $dir = sys_get_temp_dir().'/compose-'.uniqid();
    mkdir("{$dir}/bin", 0755, true);
    file_put_contents("{$dir}/bin/docker", "#!/bin/bash\necho \"docker \$*\"\n");
    chmod("{$dir}/bin/docker", 0755);
    $script = deployScript('activate-docker', [...deployData(), 'release' => $dir]);
    file_put_contents("{$dir}/activate.sh", $script);
    $run = fn () => Process::env(['PATH' => "{$dir}/bin:".getenv('PATH')])->run(['bash', "{$dir}/activate.sh"]);

    file_put_contents("{$dir}/compose.yaml", "services:\n  web:\n    build: .\n    ports:\n      - \"8080:80\"\n");
    $fixed = $run();
    expect($fixed->successful())->toBeFalse()
        ->and($fixed->output())->toContain('compose.yaml must publish the web port as "${PORT}:<container port>"')
        ->not->toContain('docker compose');

    file_put_contents("{$dir}/compose.yaml", "services:\n  web:\n    build: .\n    ports:\n      - \"127.0.0.1:\${PORT}:80\"\n");
    $ok = $run();
    expect($ok->successful())->toBeTrue($ok->errorOutput())
        ->and($ok->output())->toContain('docker compose -p shop-green');
})->skipOnWindows();

it('waits for a slow app to start answering before judging it', function () {
    $dir = sys_get_temp_dir().'/health-'.uniqid();
    mkdir("{$dir}/bin", 0755, true);
    // curl answers 000 (nothing listening) five times, then 200.
    file_put_contents("{$dir}/bin/curl", "#!/bin/bash\nn=\$(cat {$dir}/n 2>/dev/null || echo 0); n=\$((n+1)); echo \$n > {$dir}/n\nif [ \$n -le 5 ]; then printf 000; exit 7; fi\nprintf 200\n");
    file_put_contents("{$dir}/bin/sleep", "#!/bin/bash\nexit 0\n");
    chmod("{$dir}/bin/curl", 0755);
    chmod("{$dir}/bin/sleep", 0755);
    file_put_contents("{$dir}/check.sh", deployScript('health-check', [...deployData(), 'hostHeader' => null]));

    $result = Process::env(['PATH' => "{$dir}/bin:".getenv('PATH')])->run(['bash', "{$dir}/check.sh"]);

    expect($result->successful())->toBeTrue($result->output())
        ->and($result->output())->toContain('Waiting for the app to start')
        ->toContain('::http:: 200');
})->skipOnWindows();

it('includes ERESOLVE --legacy-peer-deps fallback in the npm install script', function () {
    $script = deployScript('install-node', [...deployData(), 'packageManager' => 'npm']);

    expect($script)->toContain('npm ci')
        ->toContain('npm install --no-audit --no-fund')
        ->toContain('ERESOLVE')
        ->toContain('--legacy-peer-deps');
});

it('retries npm install with --legacy-peer-deps only on ERESOLVE peer dependency conflicts', function () {
    $dir = sys_get_temp_dir().'/npm-install-'.uniqid();
    mkdir("{$dir}/bin", 0755, true);
    mkdir("{$dir}/shared", 0755, true);
    mkdir("{$dir}/release", 0755, true);
    touch("{$dir}/shared/.env.node");

    $script = deployScript('install-node', [
        ...deployData(),
        'appPath' => $dir,
        'release' => "{$dir}/release",
        'packageManager' => 'npm',
    ]);
    file_put_contents("{$dir}/install.sh", $script);

    $run = fn () => Process::env(['PATH' => "{$dir}/bin:".getenv('PATH')])->run(['bash', "{$dir}/install.sh"]);

    // 1. Normal install succeeds without --legacy-peer-deps.
    file_put_contents("{$dir}/bin/npm", "#!/bin/bash\necho \"npm \$*\" >> {$dir}/calls.log\nexit 0\n");
    chmod("{$dir}/bin/npm", 0755);
    $ok = $run();
    expect($ok->successful())->toBeTrue($ok->output())
        ->and(file_get_contents("{$dir}/calls.log"))->toBe("npm install --no-audit --no-fund\n");

    // 2. ERESOLVE conflict with package-lock.json retries with npm ci --legacy-peer-deps and succeeds.
    @unlink("{$dir}/calls.log");
    touch("{$dir}/release/package-lock.json");
    file_put_contents("{$dir}/bin/npm", <<<BASH
#!/bin/bash
echo "npm \$*" >> {$dir}/calls.log
for arg in "\$@"; do
    if [ "\$arg" = "--legacy-peer-deps" ]; then
        exit 0
    fi
done
echo "npm error code ERESOLVE" >&2
echo "npm error Conflicting peer dependency: esbuild@0.28.2" >&2
exit 1
BASH
    );
    chmod("{$dir}/bin/npm", 0755);
    $eresolve = $run();
    expect($eresolve->successful())->toBeTrue($eresolve->output())
        ->and($eresolve->output())->toContain('retrying with --legacy-peer-deps')
        ->and(file_get_contents("{$dir}/calls.log"))->toBe("npm ci\nnpm ci --legacy-peer-deps\n");

    // 3. Non-ERESOLVE failure does not retry with --legacy-peer-deps and exits non-zero.
    @unlink("{$dir}/calls.log");
    @unlink("{$dir}/release/package-lock.json");
    file_put_contents("{$dir}/bin/npm", "#!/bin/bash\necho \"npm \$*\" >> {$dir}/calls.log\necho \"npm error code ENOTFOUND\" >&2\nexit 1\n");
    chmod("{$dir}/bin/npm", 0755);
    $otherFailure = $run();
    expect($otherFailure->successful())->toBeFalse()
        ->and(file_get_contents("{$dir}/calls.log"))->toBe("npm install --no-audit --no-fund\n");
})->skipOnWindows();

it('prints the pm2 logs only for a pm2 app whose health check fails', function () {
    $pm2 = deployScript('health-check', [...deployData(), 'pm2Name' => 'shop-green']);
    $plain = deployScript('health-check', deployData());

    expect($pm2)->toContain("pm2 describe 'shop-green'")
        ->toContain("pm2 logs 'shop-green' --lines 40 --nostream --raw")
        ->and(strpos($pm2, 'pm2 logs'))->toBeGreaterThan(strpos($pm2, '::http::'))
        ->and($plain)->not->toContain('pm2 logs')->not->toContain('pm2 describe');
    bashAccepts($pm2);
});

it('renders every build machine script as valid strict bash', function (string $view, array $data) {
    $script = app(ScriptRenderer::class)->render($view, $data);

    expect($script)->toStartWith("#!/usr/bin/env bash\nset -euo pipefail\n");
    bashAccepts($script);
})->with([
    'cloud-init' => ['build-machine.cloud-init', ['publicKey' => 'ssh-ed25519 AAAA test', 'nodeMajor' => 22]],
    'prepare' => ['build-machine.prepare', ['repositoryUrl' => 'git@github.com:a/b.git', 'branch' => 'main', 'commitSha' => 'abc1234', 'pin' => 'pnpm@9.12.0']],
    'prepare bun' => ['build-machine.prepare', ['repositoryUrl' => 'git@github.com:a/b.git', 'branch' => 'main', 'commitSha' => null, 'pin' => 'bun@1.1.30']],
    'pack' => ['build-machine.pack', ['putUrl' => 'https://x.r2.dev/k?X-Amz-Signature=1']],
    'unpack' => ['deploy.unpack-boost', ['release' => '/home/upentra/apps/a/releases/1', 'appPath' => '/home/upentra/apps/a', 'getUrl' => 'https://x.r2.dev/k?a=1&b=2', 'sha256' => str_repeat('a', 64)]],
]);
