<?php

declare(strict_types=1);

use App\Domains\Monitoring\Jobs\PruneMetrics;
use App\Domains\Monitoring\Jobs\RollupMetrics;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    $this->server = Server::factory()->ready()->create();
});

function rawSample(Server $server, string $at, array $values = []): void
{
    ServerMetric::query()->create([
        'server_id' => $server->id, 'recorded_at' => $at, 'cpu_percent' => 10, 'load1' => 0.5,
        'memory_used_mb' => 500, 'memory_total_mb' => 1000, 'disk_used_gb' => 20, 'disk_total_gb' => 100,
        'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$values,
    ]);
}

function rollupRow(Server $server, string $resolution, string $bucket): ?ServerMetricRollup
{
    return ServerMetricRollup::query()->where('server_id', $server->id)->where('resolution', $resolution)
        ->where('bucket_at', $bucket)->first();
}

it('averages each completed five-minute bucket and keeps the peak', function () {
    Date::setTestNow('2026-11-23 10:07:00');
    rawSample($this->server, '2026-11-23 10:00:00', ['cpu_percent' => 10, 'memory_used_mb' => 400, 'disk_used_gb' => 20]);
    rawSample($this->server, '2026-11-23 10:02:30', ['cpu_percent' => 50, 'memory_used_mb' => 600, 'disk_used_gb' => 21]);
    rawSample($this->server, '2026-11-23 10:04:59', ['cpu_percent' => 30, 'memory_used_mb' => 500, 'disk_used_gb' => 22]);
    rawSample($this->server, '2026-11-23 10:05:30', ['cpu_percent' => 99]); // the 10:05 bucket isn't complete yet

    (new RollupMetrics)->handle();

    $row = rollupRow($this->server, '5m', '2026-11-23 10:00:00');
    expect((float) $row->cpu_avg)->toBe(30.0)
        ->and((float) $row->cpu_max)->toBe(50.0)
        ->and($row->memory_used_avg_mb)->toBe(500)
        ->and($row->memory_total_mb)->toBe(1000)
        ->and((float) $row->disk_used_gb)->toBe(22.0)
        ->and((float) $row->disk_total_gb)->toBe(100.0)
        ->and(rollupRow($this->server, '5m', '2026-11-23 10:05:00'))->toBeNull();
});

it('computes network rates from counter deltas and treats a reset as zero', function () {
    Date::setTestNow('2026-11-23 10:07:00');
    rawSample($this->server, '2026-11-23 10:00:00', ['net_rx_bytes' => 1_000, 'net_tx_bytes' => 500]);
    rawSample($this->server, '2026-11-23 10:01:00', ['net_rx_bytes' => 7_000, 'net_tx_bytes' => 3_500]);
    rawSample($this->server, '2026-11-23 10:02:00', ['net_rx_bytes' => 200, 'net_tx_bytes' => 100]);   // reboot
    rawSample($this->server, '2026-11-23 10:03:00', ['net_rx_bytes' => 6_200, 'net_tx_bytes' => 3_100]);

    (new RollupMetrics)->handle();

    // (6000 + 0 + 6000) bytes over 180 s; (3000 + 0 + 3000) over 180 s.
    $row = rollupRow($this->server, '5m', '2026-11-23 10:00:00');
    expect($row->net_rx_bps)->toBe(67)->and($row->net_tx_bps)->toBe(33);
});

it('records zero traffic for a bucket with a single sample', function () {
    Date::setTestNow('2026-11-23 10:07:00');
    rawSample($this->server, '2026-11-23 10:01:00', ['net_rx_bytes' => 99_999]);

    (new RollupMetrics)->handle();

    expect(rollupRow($this->server, '5m', '2026-11-23 10:00:00')->net_rx_bps)->toBe(0);
});

it('rolls completed hours up from the five-minute rollups', function () {
    Date::setTestNow('2026-11-23 11:02:00');
    foreach (range(0, 11) as $i) {
        ServerMetricRollup::query()->create([
            'server_id' => $this->server->id, 'resolution' => '5m', 'bucket_at' => Date::parse('2026-11-23 10:00:00')->addMinutes($i * 5),
            'cpu_avg' => $i < 6 ? 10 : 30, 'cpu_max' => $i === 3 ? 95 : 40, 'memory_used_avg_mb' => 500, 'memory_total_mb' => 1000,
            'disk_used_gb' => 20 + $i, 'disk_total_gb' => 100, 'net_rx_bps' => 100, 'net_tx_bps' => 50,
        ]);
    }

    (new RollupMetrics)->handle();

    $hour = rollupRow($this->server, '1h', '2026-11-23 10:00:00');
    expect((float) $hour->cpu_avg)->toBe(20.0)
        ->and((float) $hour->cpu_max)->toBe(95.0)
        ->and((float) $hour->disk_used_gb)->toBe(31.0)
        ->and($hour->net_rx_bps)->toBe(100)
        ->and(rollupRow($this->server, '1h', '2026-11-23 11:00:00'))->toBeNull();
});

it('is harmless to run again, including after late samples arrive', function () {
    Date::setTestNow('2026-11-23 10:07:00');
    rawSample($this->server, '2026-11-23 10:01:00', ['cpu_percent' => 10]);
    (new RollupMetrics)->handle();
    (new RollupMetrics)->handle();
    expect(ServerMetricRollup::query()->where('resolution', '5m')->count())->toBe(1);

    rawSample($this->server, '2026-11-23 10:03:00', ['cpu_percent' => 30]); // flushed late
    Date::setTestNow('2026-11-23 10:12:00');
    (new RollupMetrics)->handle();

    expect(ServerMetricRollup::query()->where('resolution', '5m')->where('bucket_at', '2026-11-23 10:00:00')->count())->toBe(1)
        ->and((float) rollupRow($this->server, '5m', '2026-11-23 10:00:00')->cpu_avg)->toBe(20.0);
});

it('prunes five-minute rollups after 30 days and hourly ones after a year', function () {
    Date::setTestNow('2026-11-23 12:00:00');
    $make = fn (string $resolution, string $at) => ServerMetricRollup::query()->create([
        'server_id' => $this->server->id, 'resolution' => $resolution, 'bucket_at' => $at, 'cpu_avg' => 1, 'cpu_max' => 1,
        'memory_used_avg_mb' => 1, 'memory_total_mb' => 1, 'disk_used_gb' => 1, 'disk_total_gb' => 1, 'net_rx_bps' => 0, 'net_tx_bps' => 0,
    ]);
    $make('5m', '2026-10-23 11:55:00');
    $make('5m', '2026-10-24 12:00:00');
    $make('1h', '2025-11-23 11:00:00');
    $make('1h', '2025-11-24 12:00:00');

    (new PruneMetrics)->handle();

    expect(ServerMetricRollup::query()->orderBy('bucket_at')->pluck('bucket_at')->map->toDateTimeString()->all())
        ->toBe(['2025-11-24 12:00:00', '2026-10-24 12:00:00']);
});
