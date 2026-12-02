<?php

declare(strict_types=1);

use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Event::fake([ServerWentOffline::class, ServerCameOnline::class]);
    Date::setTestNow('2026-11-23 12:00:00');
    CheckHeartbeats::recordIngest(); // the metrics endpoint is receiving samples
    Sleep::fake(); // ProbeServer's pauses between SSH attempts
});

/** A ready server with an agent that last reported $secondsAgo and has been in its status for 10 minutes. */
function agentServer(int $secondsAgo, array $attributes = []): array
{
    $server = Server::factory()->ready()->create($attributes);
    $secret = str_repeat('h', 40);
    $server->forceFill(['agent_token_hash' => hash('sha256', $secret), 'last_seen_at' => now()->subSeconds($secondsAgo)])->save();
    DB::table('servers')->where('id', $server->id)->update(['updated_at' => now()->subMinutes(10)]);

    return [$server->fresh(), "{$server->ulid}.{$secret}"];
}

function heartbeat(array $overrides = []): array
{
    return [
        'recorded_at' => now()->toIso8601String(), 'cpu_percent' => 5, 'load1' => 0.1, 'memory_used_mb' => 100,
        'memory_total_mb' => 1000, 'disk_used_gb' => 1, 'disk_total_gb' => 10, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$overrides,
    ];
}

it('marks a quiet server offline only after three checks without an SSH answer, not before', function () {
    FakeSshService::install()->failConnections();
    [$quiet] = agentServer(181);
    [$recent] = agentServer(170);

    (new CheckHeartbeats)->handle();
    (new CheckHeartbeats)->handle();
    expect($quiet->fresh()->status)->toBe(ServerStatus::Ready);

    (new CheckHeartbeats)->handle();

    expect($quiet->fresh()->status)->toBe(ServerStatus::Offline)
        ->and($quiet->fresh()->unreachable_since?->toDateTimeString())->toBe('2026-11-23 12:00:00')
        ->and($quiet->events()->latest('id')->value('message'))->toBe('Not responding: no heartbeat and no SSH answer after 3 checks')
        ->and($recent->fresh()->status)->toBe(ServerStatus::Ready);
    Event::assertDispatchedTimes(ServerWentOffline::class, 1);
    Event::assertDispatched(ServerWentOffline::class, fn (ServerWentOffline $e) => $e->serverId === $quiet->id);
});

it('never marks servers without an agent or never seen as offline', function () {
    $noAgent = Server::factory()->ready()->create();
    $noAgent->forceFill(['last_seen_at' => now()->subHour()])->save();
    [$neverSeen] = agentServer(0);
    $neverSeen->forceFill(['last_seen_at' => null])->save();
    DB::table('servers')->update(['updated_at' => now()->subHour()]);

    (new CheckHeartbeats)->handle();

    expect($noAgent->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($neverSeen->fresh()->status)->toBe(ServerStatus::Ready);
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('gives a server three minutes after a status change before judging it', function () {
    [$server] = agentServer(600);
    DB::table('servers')->where('id', $server->id)->update(['updated_at' => now()->subMinute()]); // just powered on

    (new CheckHeartbeats)->handle();

    expect($server->fresh()->status)->toBe(ServerStatus::Ready);
});

it('sends one notification per transition even when the check keeps running', function () {
    FakeSshService::install()->failConnections();
    [$server] = agentServer(400);

    foreach (range(1, 5) as $_) {
        (new CheckHeartbeats)->handle();
    }

    expect($server->fresh()->status)->toBe(ServerStatus::Offline);
    Event::assertDispatchedTimes(ServerWentOffline::class, 1);
});

it('brings an unreachable server back on its next metrics post, once', function () {
    FakeSshService::install()->failConnections();
    [$server, $token] = agentServer(400);
    foreach (range(1, 3) as $_) {
        (new CheckHeartbeats)->handle();
    }
    expect($server->fresh()->status)->toBe(ServerStatus::Offline);

    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();
    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();

    $fresh = $server->fresh();
    expect($fresh->status)->toBe(ServerStatus::Ready)
        ->and($fresh->unreachable_since)->toBeNull()
        ->and($server->events()->latest('id')->value('message'))->toBe('Heartbeat received');
    Event::assertDispatchedTimes(ServerCameOnline::class, 1);
});

it('does not revive a server powered off from the panel', function () {
    [$server, $token] = agentServer(10);
    $server->transitionTo(ServerStatus::Offline, 'Powered off');

    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();

    expect($server->fresh()->status)->toBe(ServerStatus::Offline);
    Event::assertNotDispatched(ServerCameOnline::class);
});

it('stores known service states and drops unknown names and values', function () {
    [$server, $token] = agentServer(10);

    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat(['services' => [
        'nginx' => 'active', 'php8.4-fpm' => 'failed', 'mysql' => 'inactive', 'redis-server' => 'active',
        'supervisor' => 'weird', 'postgresql' => 'inactive', 'sshd' => 'active', '<script>' => 'active',
    ]]))->assertAccepted();

    expect($server->fresh()->service_status)->toEqual([
        'nginx' => 'active', 'php8.4-fpm' => 'failed', 'mysql' => 'inactive', 'redis-server' => 'active',
        'supervisor' => 'unknown', 'postgresql' => 'inactive',
    ]);
});

it('keeps accepting samples from agents that do not report services', function () {
    [$server, $token] = agentServer(10);
    $server->forceFill(['service_status' => ['nginx' => 'active']])->save();

    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();

    expect($server->fresh()->service_status)->toBe(['nginx' => 'active']);
});

it('reinstalls the agent with a fresh token as a task', function () {
    $ssh = FakeSshService::install();
    $owner = User::factory()->withPersonalTeam()->create();
    [$server] = agentServer(10, ['team_id' => $owner->current_team_id]);
    $oldHash = $server->agent_token_hash;

    $this->actingAs($owner)->post("/servers/{$server->ulid}/agent")->assertRedirect()->assertSessionHasNoErrors();

    $script = collect($ssh->scripts)->pluck('script')->implode("\n");
    expect($server->fresh()->agent_token_hash)->not->toBe($oldHash)
        ->and(ServerTask::query()->value('name'))->toBe('Update metrics agent')
        ->and($script)->toContain('systemctl is-active');

    $this->actingAs(serverMember($server, TeamRole::Viewer))->post("/servers/{$server->ulid}/agent")->assertForbidden();
});

it('marks nothing offline when no agent has reported to Upentra recently', function () {
    [$server] = agentServer(600);
    Cache::forget(CheckHeartbeats::LAST_INGEST);

    (new CheckHeartbeats)->handle();
    expect($server->fresh()->status)->toBe(ServerStatus::Ready);

    Cache::put(CheckHeartbeats::LAST_INGEST, now()->subMinutes(2)->getTimestamp());
    (new CheckHeartbeats)->handle();
    expect($server->fresh()->status)->toBe(ServerStatus::Ready);
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('holds back when most servers would go offline at once', function () {
    $servers = collect(range(1, 6))->map(fn () => agentServer(600)[0]);
    agentServer(10); // one still reporting

    (new CheckHeartbeats)->handle();

    expect($servers->map(fn (Server $s) => $s->fresh()->status)->unique()->all())->toBe([ServerStatus::Ready]);
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('still marks a few quiet servers offline among many healthy ones', function () {
    FakeSshService::install()->failConnections();
    [$quiet] = agentServer(600);
    foreach (range(1, 4) as $i) {
        agentServer(10);
    }

    foreach (range(1, ProbeServer::FAILURES_BEFORE_OFFLINE) as $_) {
        (new CheckHeartbeats)->handle();
    }

    expect($quiet->fresh()->status)->toBe(ServerStatus::Offline);
});

it('records when the metrics endpoint last received a sample', function () {
    [, $token] = agentServer(10);
    Cache::forget(CheckHeartbeats::LAST_INGEST);

    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();

    expect(Cache::get(CheckHeartbeats::LAST_INGEST))->toBe(now()->getTimestamp());
});

it('keeps the working agent token when updating the agent fails', function () {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/upentra-agent/', new CommandResult(1, 'error
', false));
    $owner = User::factory()->withPersonalTeam()->create();
    [$server, $token] = agentServer(10, ['team_id' => $owner->current_team_id]);
    $oldHash = $server->agent_token_hash;

    $this->actingAs($owner)->post("/servers/{$server->ulid}/agent")->assertSessionHasErrors('server');

    expect($server->fresh()->agent_token_hash)->toBe($oldHash);
    $this->withToken($token)->postJson('/api/agent/metrics', heartbeat())->assertAccepted();
});
