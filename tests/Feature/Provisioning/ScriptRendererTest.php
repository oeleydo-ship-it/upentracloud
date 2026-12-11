<?php

declare(strict_types=1);

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Shared\Support\Shell;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Process;

const HOSTILE = "x'; rm -rf / # \$(id) `whoami`\nnext";

function render(string $script, array $data): string
{
    return app(ScriptRenderer::class)->render($script, $data);
}

function provisionData(array $overrides = []): array
{
    return [
        'serverName' => 'web-1',
        'publicKey' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAFp upentra web-1',
        ...$overrides,
    ];
}

/** Bash must accept every rendered script. */
function assertBashSyntax(string $script): void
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

it('starts every script in strict mode', function (string $script, array $data) {
    $rendered = render($script, $data);

    expect($rendered)->toStartWith("#!/usr/bin/env bash\nset -euo pipefail\n");
    assertBashSyntax($rendered);
})->with([
    'provision' => ['provision', provisionData()],
    'install agent' => ['install-agent', ['agentToken' => '01JABC.secret', 'ingestUrl' => 'https://app.upentra.test/api/agent/metrics']],
    'byo bootstrap' => ['byo-bootstrap', ['publicKey' => 'ssh-ed25519 AAAA x', 'readyUrl' => 'https://app.upentra.test/byo/tok/ready']],
    'agent' => ['upentra-agent', []],
]);

it('installs the whole provisioning stack with step markers', function () {
    $script = render('provision', provisionData());

    foreach (['nginx', 'php8.4-fpm', 'php8.4-cli', 'mysql-server', 'redis-server', 'composer', 'supervisor', 'certbot',
        'docker-ce', 'docker-compose-plugin', 'git', 'nodejs', 'pnpm', 'bun', 'pm2', 'ufw', 'fail2ban', 'unattended-upgrades'] as $package) {
        expect($script)->toContain($package);
    }

    foreach (['system', 'packages', 'php', 'mysql', 'redis', 'docker', 'node', 'firewall', 'user', 'ssh'] as $step) {
        expect($script)->toContain("echo '::step:: {$step}'");
    }

    expect($script)->toContain('PasswordAuthentication no')
        ->toContain('PermitRootLogin prohibit-password')
        ->toContain('ufw default deny incoming')
        ->toContain('ufw default allow outgoing')
        ->toContain('ufw allow 22/tcp')->toContain('ufw allow 80/tcp')->toContain('ufw allow 443/tcp')
        ->toContain('/etc/fail2ban/jail.d/upentra.local')
        ->toContain('banaction = ufw')
        ->toContain('mode = aggressive')
        ->toContain('[nginx-http-auth]')
        ->toContain('[nginx-botsearch]')
        ->toContain('id -u upentra');
});

it('only ever places user input inside single quotes', function () {
    $script = render('provision', provisionData(['serverName' => HOSTILE, 'publicKey' => HOSTILE]));

    expect($script)->toContain(Shell::quote(HOSTILE))
        ->and(substr_count($script, 'rm -rf /'))->toBe(substr_count($script, Shell::quote(HOSTILE)));
    assertBashSyntax($script);
});

it('writes the agent token to a private env file and never prints it', function () {
    $script = render('install-agent', ['agentToken' => '01JABC.topsecret', 'ingestUrl' => 'https://app.upentra.test/api/agent/metrics']);

    expect($script)->toContain('umask 077')
        ->toContain('/etc/upentra/agent.env')
        ->toContain('chmod 600 /etc/upentra/agent.env')
        ->toContain('OnUnitActiveSec=30s');

    foreach (explode("\n", $script) as $line) {
        if (str_contains($line, 'topsecret')) {
            expect($line)->not->toMatch('/^\s*echo\b/');
        }
    }
});

it('appends the platform key once and calls home from the bootstrap script', function () {
    $script = render('byo-bootstrap', ['publicKey' => 'ssh-ed25519 AAAA upentra', 'readyUrl' => 'https://app.upentra.test/byo/abc/ready']);

    expect($script)->toContain("grep -qxF 'ssh-ed25519 AAAA upentra' /root/.ssh/authorized_keys")
        ->toContain("--fail-with-body --max-time 30 -X POST 'https://app.upentra.test/byo/abc/ready'")
        ->toContain('24.04');
});

it('builds cloud-init that authorises the server key for root', function () {
    $cloudInit = app(ScriptRenderer::class)->cloudInit("ssh-ed25519 AAAA upentra 'web'");

    expect($cloudInit)->toStartWith("#cloud-config\n")
        ->toContain("disable_root: false\n")
        ->toContain('ssh_authorized_keys:')
        ->toContain(json_encode("ssh-ed25519 AAAA upentra 'web'"));
});

it('hardens SSH in a drop-in that wins over images that allow passwords, and verifies it', function () {
    $script = render('provision', provisionData());

    expect($script)->toContain('/etc/ssh/sshd_config.d/00-upentra.conf')
        ->not->toContain('99-upentra.conf')
        ->toContain('SSHD_EFFECTIVE=$(sshd -T)')
        ->toContain("grep -qi '^passwordauthentication no'");
});

it('calls home and shows the panel message if that fails', function () {
    expect(render('byo-bootstrap', ['publicKey' => 'k', 'readyUrl' => 'https://x/ready']))
        ->toContain("curl -sS --fail-with-body --max-time 30 -X POST 'https://x/ready'")
        ->toContain('printf \'  %s\n\' "$reply" >&2');
});

it('keeps the newline after @sh with nested parentheses', function () {
    $out = Blade::render("A=@sh(trim(strtolower(\$x)))\nB=1\n", ['x' => ' Web ']);

    expect($out)->toBe("A='web'\nB=1\n");
});

it('never puts the agent token on a command line', function () {
    $install = render('install-agent', ['agentToken' => '01JABC.topsecret', 'ingestUrl' => 'https://x/api/agent/metrics']);
    $agent = render('upentra-agent', []);

    expect($install)->toContain('/etc/upentra/agent-auth.header')
        ->toContain('chmod 600 /etc/upentra/agent-auth.header')
        ->and($agent)->toContain('-H @/etc/upentra/agent-auth.header')
        ->not->toContain('Bearer ${UPENTRA_TOKEN}');
});
