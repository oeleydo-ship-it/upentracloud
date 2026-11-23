<?php

declare(strict_types=1);

use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Monitoring\Services\MetricSeries;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    Date::setTestNow('2026-11-23 12:00:00');
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

function rollupAt(Server $server, string $resolution, string $at, array $values = []): void
{
    ServerMetricRollup::query()->create([
        'server_id' => $server->id, 'resolution' => $resolution, 'bucket_at' => $at, 'cpu_avg' => 20, 'cpu_max' => 40,
        'memory_used_avg_mb' => 250, 'memory_total_mb' => 1000, 'disk_used_gb' => 50, 'disk_total_gb' => 200,
        'net_rx_bps' => 1000, 'net_tx_bps' => 500, ...$values,
    ]);
}

function rawAt(Server $server, string $at, array $values = []): void
{
    ServerMetric::query()->create([
        'server_id' => $server->id, 'recorded_at' => $at, 'cpu_percent' => 10, 'load1' => 0.1,
        'memory_used_mb' => 500, 'memory_total_mb' => 1000, 'disk_used_gb' => 10, 'disk_total_gb' => 100,
        'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$values,
    ]);
}

it('serves the last hour from raw samples with rates between samples', function () {
    rawAt($this->server, '2026-11-23 10:30:00'); // older than an hour
    rawAt($this->server, '2026-11-23 11:30:00', ['net_rx_bytes' => 1000, 'net_tx_bytes' => 100]);
    rawAt($this->server, '2026-11-23 11:30:30', ['cpu_percent' => 35.55, 'net_rx_bytes' => 4000, 'net_tx_bytes' => 700]);
    rawAt($this->server, '2026-11-23 11:31:00', ['net_rx_bytes' => 10, 'net_tx_bytes' => 10]); // reset

    $points = MetricSeries::for($this->server, '1h');

    expect($points)->toHaveCount(3)
        ->and($points[0])->toBe(['t' => Date::parse('2026-11-23 11:30:00')->getTimestamp(), 'cpu' => 10.0, 'cpuMax' => 10.0, 'memoryPercent' => 50.0, 'diskPercent' => 10.0, 'rxBps' => 0, 'txBps' => 0])
        ->and($points[1]['cpu'])->toBe(35.6)
        ->and($points[1]['rxBps'])->toBe(100)
        ->and($points[1]['txBps'])->toBe(20)
        ->and($points[2]['rxBps'])->toBe(0);
});

it('uses five-minute rollups for a day and a week', function (string $range, int $expected) {
    rollupAt($this->server, '5m', '2026-11-23 11:00:00');
    rollupAt($this->server, '5m', '2026-11-20 11:00:00');
    rollupAt($this->server, '5m', '2026-11-10 11:00:00');
    rollupAt($this->server, '1h', '2026-11-23 10:00:00');

    $points = MetricSeries::for($this->server, $range);

    expect($points)->toHaveCount($expected)
        ->and(end($points))->toBe(['t' => Date::parse('2026-11-23 11:00:00')->getTimestamp(), 'cpu' => 20.0, 'cpuMax' => 40.0, 'memoryPercent' => 25.0, 'diskPercent' => 25.0, 'rxBps' => 1000, 'txBps' => 500]);
})->with([['24h', 1], ['7d', 2]]);

it('downsamples 30 days of five-minute rollups to hours and omits missing buckets', function () {
    rollupAt($this->server, '5m', '2026-11-22 10:00:00', ['cpu_avg' => 10, 'cpu_max' => 20, 'disk_used_gb' => 40]);
    rollupAt($this->server, '5m', '2026-11-22 10:05:00', ['cpu_avg' => 30, 'cpu_max' => 90, 'disk_used_gb' => 60]);
    rollupAt($this->server, '5m', '2026-11-22 13:00:00');

    $points = MetricSeries::for($this->server, '30d');

    expect($points)->toHaveCount(2)
        ->and($points[0]['t'])->toBe(Date::parse('2026-11-22 10:00:00')->getTimestamp())
        ->and($points[0]['cpu'])->toBe(20.0)
        ->and($points[0]['cpuMax'])->toBe(90.0)
        ->and($points[0]['diskPercent'])->toBe(30.0)
        ->and($points[1]['t'])->toBe(Date::parse('2026-11-22 13:00:00')->getTimestamp());
});

it('uses hourly rollups for a year', function () {
    rollupAt($this->server, '1h', '2026-01-01 10:00:00');
    rollupAt($this->server, '1h', '2025-11-01 10:00:00');
    rollupAt($this->server, '5m', '2026-11-23 11:00:00');

    expect(MetricSeries::for($this->server, '1y'))->toHaveCount(1);
});

it('serves graphs as JSON to team members only', function () {
    rollupAt($this->server, '5m', '2026-11-23 11:00:00');

    $this->actingAs(serverMember($this->server, TeamRole::Viewer))->getJson("/servers/{$this->server->ulid}/metrics?range=24h")
        ->assertOk()->assertJsonCount(1, 'points')->assertJsonPath('range', '24h');
    $this->actingAs($this->owner)->getJson("/servers/{$this->server->ulid}/metrics?range=2d")->assertUnprocessable();
    $this->actingAs($this->owner)->getJson('/servers/'.Server::factory()->ready()->create()->ulid.'/metrics?range=24h')->assertNotFound();
});
