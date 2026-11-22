<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\Exceptions\HostKeyMismatch;
use App\Domains\Ssh\KeyGenerator;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Runs against the test-only sshd container:
 *   docker compose --profile testing up -d sshd
 *   SSH_TEST_HOST=sshd bin/dev test --group=integration
 */
uses(RefreshDatabase::class)->group('integration');

beforeEach(function () {
    if (! env('SSH_TEST_HOST')) {
        $this->markTestSkipped('Set SSH_TEST_HOST to run SSH integration tests.');
    }

    $this->server = Server::factory()->ready((string) env('SSH_TEST_HOST'))->create();
    $private = (string) file_get_contents(base_path('tests/Support/ssh/test_ed25519'));
    $public = trim((string) file_get_contents(base_path('tests/Support/ssh/test_ed25519.pub')));
    SshKey::query()->create([
        'server_id' => $this->server->id,
        'public_key' => $public,
        'private_key' => $private,
        'fingerprint' => KeyGenerator::fingerprint($public),
    ]);
    $this->ssh = app(PhpseclibSshService::class);
});

it('runs a command and streams its output', function () {
    $chunks = '';
    $result = $this->ssh->execute($this->server, 'echo hello && whoami', function (string $c) use (&$chunks) {
        $chunks .= $c;
    });

    expect($result->exitCode)->toBe(0)
        ->and($result->output)->toContain('hello')->toContain('root')
        ->and($chunks)->toContain('hello');
});

it('propagates exit codes and flags timeouts', function () {
    expect($this->ssh->execute($this->server, 'exit 3')->exitCode)->toBe(3);

    $slow = $this->ssh->execute($this->server, 'sleep 5', timeout: 1);
    expect($slow->timedOut)->toBeTrue()
        ->and($slow->successful())->toBeFalse();
});

it('runs a script with strict mode and cleans it up', function () {
    $result = $this->ssh->runScript($this->server, "#!/usr/bin/env bash\nset -euo pipefail\necho step-one\nfalse\necho never");

    expect($result->exitCode)->not->toBe(0)
        ->and($result->output)->toContain('step-one')->not->toContain('never')
        ->and($this->ssh->execute($this->server, 'ls /root/.upentra/*.sh 2>/dev/null | wc -l')->output)->toContain('0');
});

it('uploads and downloads files', function () {
    $this->ssh->upload($this->server, "line one\nline two\n", '/tmp/upentra-test.txt');

    expect($this->ssh->download($this->server, '/tmp/upentra-test.txt'))->toBe("line one\nline two\n")
        ->and($this->ssh->readLog($this->server, '/tmp/upentra-test.txt', 1))->toContain('line two');
});

it('pins the host key on first connect and refuses a changed one', function () {
    expect($this->ssh->checkConnection($this->server))->toBeTrue();
    $pinned = $this->server->fresh()->host_key_fingerprint;
    expect($pinned)->toStartWith('SHA256:');

    $this->server->forceFill(['host_key_fingerprint' => 'SHA256:not-the-real-one'])->save();

    expect(fn () => $this->ssh->execute($this->server->fresh(), 'true'))->toThrow(HostKeyMismatch::class);
});
