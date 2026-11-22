<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\KeyGenerator;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Deploys a real public repository (a static site) to the test-only sshd container
 * through the real pipeline: SFTP uploads, every deploy script, nginx -t and reload,
 * and a health check through nginx. The container has no systemd, so a shim maps
 * `systemctl reload nginx` to `nginx -s reload`; it needs internet access for git.
 *   SSH_TEST_HOST=sshd bin/dev test --group=integration
 */
uses(RefreshDatabase::class)->group('integration');

beforeEach(function () {
    if (! env('SSH_TEST_HOST')) {
        $this->markTestSkipped('Set SSH_TEST_HOST to run SSH integration tests.');
    }

    $this->server = Server::factory()->ready((string) env('SSH_TEST_HOST'))->create();
    $public = trim((string) file_get_contents(base_path('tests/Support/ssh/test_ed25519.pub')));
    SshKey::query()->create([
        'server_id' => $this->server->id,
        'public_key' => $public,
        'private_key' => (string) file_get_contents(base_path('tests/Support/ssh/test_ed25519')),
        'fingerprint' => KeyGenerator::fingerprint($public),
    ]);
    app()->instance(SshService::class, app(PhpseclibSshService::class));

    // What provisioning would have set up (minus systemd).
    $setup = app(SshService::class)->execute($this->server, implode(' && ', [
        'id -u upentra >/dev/null 2>&1 || useradd --create-home --shell /bin/bash upentra',
        "printf 'upentra ALL=(ALL) NOPASSWD:ALL\\n' > /etc/sudoers.d/upentra && chmod 440 /etc/sudoers.d/upentra",
        "printf '#!/bin/sh\\n[ \"$1 $2\" = \"reload nginx\" ] && exec nginx -s reload\\nexit 0\\n' > /usr/local/bin/systemctl && chmod 755 /usr/local/bin/systemctl",
        'mkdir -p /etc/nginx/sites-enabled /etc/nginx/sites-available',
        '(pgrep -x nginx >/dev/null || nginx)',
    ]), timeout: 60);
    expect($setup->successful())->toBeTrue($setup->output);
});

it('deploys a public static site and serves it through nginx', function () {
    $app = Application::factory()->type(AppType::Static)->create([
        'server_id' => $this->server->id,
        'team_id' => $this->server->team_id,
        'name' => 'spoon', 'slug' => 'spoon-'.strtolower(substr((string) Str::ulid(), -6)),
        'repository_url' => 'https://github.com/octocat/Spoon-Knife.git',
        'branch' => 'main',
    ]);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::Completed, (string) $deployment->failure_reason."\n".$deployment->stages()->pluck('output')->implode("\n"))
        ->and($deployment->commit_sha)->toMatch('/^[0-9a-f]{40}$/');

    $page = app(SshService::class)->execute($this->server, "curl -s -H 'Host: {$app->slug}.upentra.internal' http://127.0.0.1/");
    expect($page->output)->toContain('Spoon-Knife');

    $env = app(SshService::class)->execute($this->server, "stat -c '%a %U' {$app->path()}/shared/.env");
    expect(trim($env->output))->toBe('600 upentra');
});
