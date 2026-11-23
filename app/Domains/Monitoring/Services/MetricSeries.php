<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Monitoring\Jobs\RollupMetrics;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Graph points for a server. Sources by range: 1h raw samples, 24h and 7d 5-minute
 * rollups, 30d 5-minute rollups averaged per hour, 1y hourly rollups. Missing buckets
 * are left out rather than drawn as zero.
 *
 * @phpstan-type Point array{t: int, cpu: float, cpuMax: float, memoryPercent: float, diskPercent: float, rxBps: int, txBps: int}
 */
final class MetricSeries
{
    public const RANGES = ['1h', '24h', '7d', '30d', '1y'];

    /** @return list<Point> */
    public static function for(Server $server, string $range): array
    {
        return match ($range) {
            '1h' => self::raw($server),
            '24h' => self::rollups($server, ServerMetricRollup::FIVE_MINUTES, Date::now()->subDay()),
            '7d' => self::rollups($server, ServerMetricRollup::FIVE_MINUTES, Date::now()->subDays(7)),
            '30d' => self::hourly(self::rollupRows($server, ServerMetricRollup::FIVE_MINUTES, Date::now()->subDays(30))),
            '1y' => self::rollups($server, ServerMetricRollup::HOUR, Date::now()->subYear()),
            default => throw new \InvalidArgumentException("Unknown range {$range}."),
        };
    }

    /** @return list<Point> */
    private static function raw(Server $server): array
    {
        $points = [];
        $previous = null;

        foreach (ServerMetric::query()->where('server_id', $server->id)->where('recorded_at', '>=', Date::now()->subHour())->orderBy('recorded_at')->get() as $m) {
            $seconds = $previous === null ? 0 : $m->recorded_at->getTimestamp() - $previous->recorded_at->getTimestamp();
            $rate = fn (int $now, int $before) => $seconds > 0 ? (int) round(max(0, $now - $before) / $seconds) : 0;
            $cpu = round((float) $m->cpu_percent, 1);

            $points[] = [
                't' => $m->recorded_at->getTimestamp(),
                'cpu' => $cpu,
                'cpuMax' => $cpu,
                'memoryPercent' => self::percent($m->memory_used_mb, $m->memory_total_mb),
                'diskPercent' => self::percent((float) $m->disk_used_gb, (float) $m->disk_total_gb),
                'rxBps' => $previous === null ? 0 : $rate($m->net_rx_bytes, $previous->net_rx_bytes),
                'txBps' => $previous === null ? 0 : $rate($m->net_tx_bytes, $previous->net_tx_bytes),
            ];
            $previous = $m;
        }

        return $points;
    }

    /** @return list<Point> */
    private static function rollups(Server $server, string $resolution, \DateTimeInterface $since): array
    {
        return array_values(self::rollupRows($server, $resolution, $since)->map(fn (ServerMetricRollup $r) => [
            't' => $r->bucket_at->getTimestamp(),
            'cpu' => round((float) $r->cpu_avg, 1),
            'cpuMax' => round((float) $r->cpu_max, 1),
            'memoryPercent' => self::percent($r->memory_used_avg_mb, $r->memory_total_mb),
            'diskPercent' => self::percent((float) $r->disk_used_gb, (float) $r->disk_total_gb),
            'rxBps' => $r->net_rx_bps,
            'txBps' => $r->net_tx_bps,
        ])->all());
    }

    /**
     * @param  Collection<int, ServerMetricRollup>  $rows
     * @return list<Point>
     */
    private static function hourly(Collection $rows): array
    {
        return array_values($rows
            ->groupBy(fn (ServerMetricRollup $r) => RollupMetrics::floor($r->bucket_at, 3600)->getTimestamp())
            ->map(function (Collection $hour, int|string $t) {
                /** @var ServerMetricRollup $last */
                $last = $hour->last();

                return [
                    't' => (int) $t,
                    'cpu' => round((float) $hour->avg(fn (ServerMetricRollup $r) => (float) $r->cpu_avg), 1),
                    'cpuMax' => round((float) $hour->max(fn (ServerMetricRollup $r) => (float) $r->cpu_max), 1),
                    'memoryPercent' => round((float) $hour->avg(fn (ServerMetricRollup $r) => self::percent($r->memory_used_avg_mb, $r->memory_total_mb)), 1),
                    'diskPercent' => self::percent((float) $last->disk_used_gb, (float) $last->disk_total_gb),
                    'rxBps' => (int) round((float) $hour->avg('net_rx_bps')),
                    'txBps' => (int) round((float) $hour->avg('net_tx_bps')),
                ];
            })->all());
    }

    /** @return Collection<int, ServerMetricRollup> */
    private static function rollupRows(Server $server, string $resolution, \DateTimeInterface $since): Collection
    {
        return ServerMetricRollup::query()
            ->where('server_id', $server->id)->where('resolution', $resolution)->where('bucket_at', '>=', $since)
            ->orderBy('bucket_at')->get();
    }

    private static function percent(int|float $used, int|float $total): float
    {
        return $total > 0 ? round($used / $total * 100, 1) : 0.0;
    }
}
