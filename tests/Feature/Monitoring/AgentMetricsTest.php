<?php

declare(strict_types=1);

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Jobs\FlushMetrics;
use App\Domains\Monitoring\Jobs\PruneMetrics;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use Illuminate\Console\Scheduling\Schedule;

/** @return array{0: Server, 1: string} a ready server and its agent token */
function serverWithAgentToken(): array
{
    $server = Server::factory()->ready()->create();
    $secret = str_repeat('s', 40);
    $server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

    return [$server, "{$server->ulid}.{$secret}"];
}

function sample(array $overrides = []): array
{
    return [
        'recorded_at' => now()->toIso8601String(),
        'cpu_percent' => 12.5,
        'load1' => 0.42,
        'memory_used_mb' => 512,
        'memory_total_mb' => 1024,
        'disk_used_gb' => 4.2,
        'disk_total_gb' => 25,
        'net_rx_bytes' => 1000,
        'net_tx_bytes' => 2000,
        ...$overrides,
    ];
}

it('accepts a sample, stores it on flush and marks the server seen', function () {
    [$server, $token] = serverWithAgentToken();

    $this->withToken($token)->postJson('/api/agent/metrics', sample())->assertAccepted();
    expect(ServerMetric::query()->count())->toBe(0);

    (new FlushMetrics)->handle(app(MetricsBuffer::class));

    $metric = ServerMetric::query()->sole();
    expect($metric->server_id)->toBe($server->id)
        ->and((float) $metric->cpu_percent)->toBe(12.5)
        ->and($metric->memory_used_mb)->toBe(512)
        ->and($server->fresh()->last_seen_at)->not->toBeNull();
});

it("rejects a token used with another server's id", function () {
    [, $tokenA] = serverWithAgentToken();
    [$serverB] = serverWithAgentToken();
    $secretA = explode('.', $tokenA)[1].'x';

    $this->withToken("{$serverB->ulid}.{$secretA}")->postJson('/api/agent/metrics', sample())->assertUnauthorized();
    $this->withToken('nonsense')->postJson('/api/agent/metrics', sample())->assertUnauthorized();
    $this->postJson('/api/agent/metrics', sample())->assertUnauthorized();
});

it('rejects tokens of deleted servers', function () {
    [$server, $token] = serverWithAgentToken();
    $server->forceFill(['status' => ServerStatus::Deleted])->save();
    $server->delete();

    $this->withToken($token)->postJson('/api/agent/metrics', sample())->assertUnauthorized();
});

it('validates the payload', function () {
    [, $token] = serverWithAgentToken();

    $this->withToken($token)->postJson('/api/agent/metrics', sample(['cpu_percent' => 150, 'memory_total_mb' => 'lots']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cpu_percent', 'memory_total_mb']);
});

it('uses server time when the agent clock is far off', function () {
    [, $token] = serverWithAgentToken();

    $this->withToken($token)->postJson('/api/agent/metrics', sample(['recorded_at' => '2001-01-01T00:00:00Z']))->assertAccepted();
    (new FlushMetrics)->handle(app(MetricsBuffer::class));

    expect(ServerMetric::query()->sole()->recorded_at->diffInMinutes(now(), true))->toBeLessThan(1);
});

it('rate limits each server to six samples a minute', function () {
    [, $token] = serverWithAgentToken();

    foreach (range(1, 6) as $i) {
        $this->withToken($token)->postJson('/api/agent/metrics', sample())->assertAccepted();
    }

    $this->withToken($token)->postJson('/api/agent/metrics', sample())->assertTooManyRequests();
});

it('prunes samples older than 48 hours', function () {
    [$server] = serverWithAgentToken();
    $row = fn ($at) => ['server_id' => $server->id, 'recorded_at' => $at, 'cpu_percent' => 1, 'load1' => 0, 'memory_used_mb' => 1,
        'memory_total_mb' => 2, 'disk_used_gb' => 1, 'disk_total_gb' => 2, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0];
    ServerMetric::query()->insert([$row(now()->subHours(49)), $row(now()->subHours(47))]);

    (new PruneMetrics)->handle();

    expect(ServerMetric::query()->count())->toBe(1);
});

it('flushes and prunes on a schedule', function () {
    $names = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->description);

    expect($names)->toContain('Flush buffered metrics')->toContain('Prune old metrics');
});

it('rejects values the database cannot store', function () {
    [, $token] = serverWithAgentToken();

    $this->withToken($token)->postJson('/api/agent/metrics', sample(['memory_used_mb' => 99_999_999_999, 'disk_total_gb' => 1e12]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['memory_used_mb', 'disk_total_gb']);
});

it('keeps the good samples when one buffered sample cannot be stored', function () {
    [$server] = serverWithAgentToken();
    $buffer = app(MetricsBuffer::class);
    $row = fn (array $o = []) => [
        'server_id' => $server->id, 'recorded_at' => now()->toDateTimeString(), 'cpu_percent' => 1.0, 'load1' => 0.1,
        'memory_used_mb' => 1, 'memory_total_mb' => 2, 'disk_used_gb' => 1.0, 'disk_total_gb' => 2.0,
        'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$o,
    ];
    $buffer->push($row());
    $buffer->push($row(['memory_used_mb' => 99_999_999_999]));
    $buffer->push($row());

    (new FlushMetrics)->handle($buffer);

    expect(ServerMetric::query()->count())->toBe(2);
});
