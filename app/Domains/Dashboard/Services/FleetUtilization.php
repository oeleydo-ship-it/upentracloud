<?php

declare(strict_types=1);

namespace App\Domains\Dashboard\Services;

use App\Domains\Monitoring\Services\MetricSeries;
use App\Domains\Servers\Models\Server;

/**
 * CPU, memory, disk and network for all of the current team's servers, built only from
 * the samples and rollups the agents stored (MetricSeries). Per time bucket each server's
 * points are averaged first; then CPU, memory and disk are averaged across servers and
 * network rates are summed. Buckets no server reported are left out, never drawn as zero.
 *
 * @phpstan-import-type Point from MetricSeries
 */
final class FleetUtilization
{
    public const RANGES = ['1h', '24h', '7d', '30d'];

    /** Bucket width per range, in seconds, so every range draws a few hundred points at most. */
    private const BUCKET = ['1h' => 60, '24h' => 300, '7d' => 1800, '30d' => 10800];

    /** At most this many servers are read for one chart. */
    public const MAX_SERVERS = 100;

    /**
     * @return array{range: string, servers: int, reporting: int, points: list<Point>}
     */
    public function for(string $range): array
    {
        if (! in_array($range, self::RANGES, true)) {
            throw new \InvalidArgumentException("Unknown range {$range}.");
        }

        $servers = Server::query()->whereNotNull('agent_token_hash')->latest('id')->limit(self::MAX_SERVERS)->get();
        $width = self::BUCKET[$range];

        /** @var array<int, array<int, list<Point>>> $buckets bucket start => server id => points */
        $buckets = [];
        $reporting = 0;

        foreach ($servers as $server) {
            $points = MetricSeries::for($server, $range);
            if ($points === []) {
                continue;
            }
            $reporting++;

            foreach ($points as $point) {
                $buckets[intdiv($point['t'], $width) * $width][$server->id][] = $point;
            }
        }

        ksort($buckets);

        $series = [];
        foreach ($buckets as $t => $byServer) {
            $perServer = array_map(self::average(...), array_values($byServer));
            $count = count($perServer);

            $series[] = [
                't' => $t,
                'cpu' => round(array_sum(array_column($perServer, 'cpu')) / $count, 1),
                'cpuMax' => round(max(array_column($perServer, 'cpuMax')), 1),
                'memoryPercent' => round(array_sum(array_column($perServer, 'memoryPercent')) / $count, 1),
                'diskPercent' => round(array_sum(array_column($perServer, 'diskPercent')) / $count, 1),
                'rxBps' => (int) array_sum(array_column($perServer, 'rxBps')),
                'txBps' => (int) array_sum(array_column($perServer, 'txBps')),
            ];
        }

        return ['range' => $range, 'servers' => $servers->count(), 'reporting' => $reporting, 'points' => $series];
    }

    /**
     * @param  list<Point>  $points
     * @return Point
     */
    private static function average(array $points): array
    {
        $n = count($points);
        $avg = fn (string $key): float => array_sum(array_column($points, $key)) / $n;

        return [
            't' => $points[0]['t'],
            'cpu' => $avg('cpu'),
            'cpuMax' => (float) max(array_column($points, 'cpuMax')),
            'memoryPercent' => $avg('memoryPercent'),
            'diskPercent' => $avg('diskPercent'),
            'rxBps' => (int) round($avg('rxBps')),
            'txBps' => (int) round($avg('txBps')),
        ];
    }
}
