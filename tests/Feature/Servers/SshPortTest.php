<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

/** @return array{0: Server, 1: string} a ready server and its agent token */
function sshPortServerWithAgent(int $port = 22): array
{
    $server = Server::factory()->byo()->create(['status' => ServerStatus::Ready, 'ssh_port' => $port]);
    $secret = str_repeat('p', 40);
    $server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

    return [$server, "{$server->ulid}.{$secret}"];
}

function sshPortSample(array $overrides = []): array
{
    return [
        'recorded_at' => now()->toIso8601String(),
        'cpu_percent' => 1, 'load1' => 0.1,
        'memory_used_mb' => 256, 'memory_total_mb' => 1024,
        'disk_used_gb' => 4, 'disk_total_gb' => 25,
        'net_rx_bytes' => 1, 'net_tx_bytes' => 1,
        ...$overrides,
    ];
}

function failedDeployReason(Server $server): string
{
    $app = Application::factory()->type(AppType::Laravel)->create(['server_id' => $server->id, 'team_id' => $server->team_id, 'slug' => 'shop', 'name' => 'shop']);
    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed);

    return (string) $deployment->fresh()->failure_reason;
}

it('classifies why a connection failed', function (string $error, string $reason) {
    expect(SshUnreachable::classify($error))->toBe($reason);
})->with([
    'refused' => ['Cannot connect to 1.2.3.4:22. Error 111. Connection refused', SshUnreachable::REFUSED],
    'timed out' => ['Cannot connect to 1.2.3.4:22. Error 110. Connection timed out', SshUnreachable::TIMEOUT],
    'phpseclib timeout' => ['Connection timed out whilst attempting to open socket connection', SshUnreachable::TIMEOUT],
    'other' => ['No route to host', SshUnreachable::UNKNOWN],
]);

it('says the port timed out, not that the server ran out of memory', function () {
    FakeSshService::install()->failConnections(SshUnreachable::TIMEOUT);
    $server = Server::factory()->byo('169.58.131.57')->create(['status' => ServerStatus::Ready]);

    $reason = failedDeployReason($server);

    expect($reason)
        ->toContain('169.58.131.57 on SSH port 22')
        ->toContain('timed out')
        ->toContain('firewall')
        ->toContain("server's Settings")
        ->not->toContain('out of memory');
});

it('says nothing listens when the port refuses the connection', function () {
    FakeSshService::install()->failConnections(SshUnreachable::REFUSED);
    $server = Server::factory()->byo()->create(['status' => ServerStatus::Ready]);

    expect(failedDeployReason($server))
        ->toContain('refused')
        ->toContain('SSH isn\'t listening on port 22')
        ->not->toContain('out of memory');
});

it('names the port the server reports when Upentra uses a different one', function () {
    FakeSshService::install()->failConnections(SshUnreachable::REFUSED);
    $server = Server::factory()->byo()->create(['status' => ServerStatus::Ready]);
    $server->forceFill(['sshd_ports' => [2222, 2223]])->save(); // two ports: not switched automatically

    expect(failedDeployReason($server))
        ->toContain('listens on port 2222, 2223')
        ->toContain('Upentra connects on port 22');
});

it('keeps the memory hint only when the server was short of memory', function () {
    FakeSshService::install()->failConnections(SshUnreachable::TIMEOUT);
    $server = Server::factory()->byo()->create(['status' => ServerStatus::Ready]);
    ServerMetric::query()->create([
        'server_id' => $server->id, 'recorded_at' => now()->subMinute(), 'cpu_percent' => 90, 'load1' => 4,
        'memory_used_mb' => 990, 'memory_total_mb' => 1024, 'disk_used_gb' => 4, 'disk_total_gb' => 25,
        'net_rx_bytes' => 1, 'net_tx_bytes' => 1,
    ]);

    expect(failedDeployReason($server))->toContain('almost out of memory');
});

it('uses the port the agent reports sshd listening on', function () {
    [$server, $token] = sshPortServerWithAgent(22);

    $this->withToken($token)->postJson('/api/agent/metrics', sshPortSample(['ssh_ports' => [2222]]))->assertAccepted();

    $fresh = $server->fresh();
    expect($fresh->ssh_port)->toBe(2222)
        ->and($fresh->sshd_ports)->toBe([2222])
        ->and($fresh->events()->latest('id')->first()?->message)->toBe('SSH port changed from 22 to 2222: the server reports sshd listening there');
});

it('keeps the port when sshd still listens on it', function () {
    [$server, $token] = sshPortServerWithAgent(22);

    $this->withToken($token)->postJson('/api/agent/metrics', sshPortSample(['ssh_ports' => [2222, 22]]))->assertAccepted();

    expect($server->fresh()->ssh_port)->toBe(22)
        ->and($server->fresh()->sshd_ports)->toBe([2222, 22]);
});

it('ignores malformed reported ports', function () {
    [$server, $token] = sshPortServerWithAgent(22);

    $this->withToken($token)->postJson('/api/agent/metrics', sshPortSample(['ssh_ports' => [0]]))->assertUnprocessable();
    $this->withToken($token)->postJson('/api/agent/metrics', sshPortSample(['ssh_ports' => ['22; rm']]))->assertUnprocessable();

    expect($server->fresh()->ssh_port)->toBe(22);
});

it('lets a server manager change the SSH port', function () {
    confirmedIdentity();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->byo()->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Ready]);

    $this->actingAs($owner)->patch("/servers/{$server->ulid}/ssh-port", ['ssh_port' => 2222])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($server->fresh()->ssh_port)->toBe(2222)
        ->and(AuditLog::query()->where('action', 'server.ssh_port_updated')->exists())->toBeTrue();

    $this->actingAs($owner)->patch("/servers/{$server->ulid}/ssh-port", ['ssh_port' => 70000])
        ->assertSessionHasErrors('ssh_port');
});

it('does not let a developer change the SSH port', function () {
    confirmedIdentity();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->byo()->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Ready]);
    $dev = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $dev->forceFill(['current_team_id' => $owner->current_team_id])->save();

    $this->actingAs($dev)->patch("/servers/{$server->ulid}/ssh-port", ['ssh_port' => 2222])->assertForbidden();

    expect($server->fresh()->ssh_port)->toBe(22);
});

it('opens the server\'s own SSH port in the firewall when provisioning', function () {
    $script = app(ScriptRenderer::class)->render('provision', ['serverName' => 'web', 'publicKey' => 'ssh-ed25519 AAAA', 'sshPort' => 2222]);

    expect($script)->toContain('ufw allow 2222/tcp')->not->toContain('ufw allow 22/tcp');
});
