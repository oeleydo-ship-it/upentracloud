<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Models\ServerMetric;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Every 5 minutes: aggregates each completed 5-minute bucket from raw samples, and each
 * completed hour from the 5-minute rollups. Rows are upserted by their unique key, and
 * each run re-reads a little of the past, so late samples are counted and re-runs are
 * harmless. Network rates are bytes per second from counter deltas inside the bucket;
 * a counter that went down (a reboot) counts as no traffic.
 */
final class RollupMetrics
{
    private const FIVE_MINUTES = 300;

    /** Samples can arrive late (agent clock skew up to 5 minutes, plus the 30 s buffer). */
    private const LATE_MINUTES = 15;

    private const FIRST_RUN_MINUTES = 30;

    private const CURSOR_5M = 'monitoring:rollup:5m';

    private const CURSOR_1H = 'monitoring:rollup:1h';

    public function handle(): void
    {
        $this->fiveMinutes();
        $this->hours();
    }

    private function fiveMinutes(): void
    {
        $end = self::floor(Date::now(), self::FIVE_MINUTES);
        $start = self::start(self::CURSOR_5M, $end, self::LATE_MINUTES * 60, self::FIRST_RUN_MINUTES * 60, 48 * 3600);

        $rows = ServerMetric::query()
            ->where('recorded_at', '>=', $start)->where('recorded_at', '<', $end)
            ->orderBy('server_id')->orderBy('recorded_at')->get()
            ->groupBy(fn (ServerMetric $m) => $m->server_id.'|'.self::floor($m->recorded_at, self::FIVE_MINUTES)->getTimestamp())
            ->map(fn (Collection $samples) => self::fromSamples($samples->values()))
            ->values()->all();

        self::upsert($rows);
        Cache::forever(self::CURSOR_5M, $end->getTimestamp());
    }

    private function hours(): void
    {
        $end = self::floor(Date::now(), 3600);
        $start = self::start(self::CURSOR_1H, $end, 3600, 3 * 3600, 30 * 86400);

        $rows = ServerMetricRollup::query()
            ->where('resolution', ServerMetricRollup::FIVE_MINUTES)
            ->where('bucket_at', '>=', $start)->where('bucket_at', '<', $end)
            ->orderBy('server_id')->orderBy('bucket_at')->get()
            ->groupBy(fn (ServerMetricRollup $r) => $r->server_id.'|'.self::floor($r->bucket_at, 3600)->getTimestamp())
            ->map(fn (Collection $buckets) => self::fromRollups($buckets->values()))
            ->values()->all();

        self::upsert($rows);
        Cache::forever(self::CURSOR_1H, $end->getTimestamp());
    }

    /**
     * Where this run starts: a little before the last run's end (to pick up late data),
     * or a short window on the first run, never further back than the source keeps data.
     */
    private static function start(string $cursorKey, CarbonInterface $end, int $overlap, int $firstRun, int $maxBack): CarbonInterface
    {
        $cursor = Cache::get($cursorKey);
        $start = is_int($cursor) ? Date::createFromTimestamp($cursor - $overlap) : $end->copy()->subSeconds($firstRun);
        $limit = $end->copy()->subSeconds($maxBack);

        return $start->lt($limit) ? $limit : $start;
    }

    /**
     * @param  Collection<int, ServerMetric>  $samples  one server's samples in one bucket, oldest first
     * @return array<string, mixed>
     */
    private static function fromSamples(Collection $samples): array
    {
        /** @var ServerMetric $first */
        $first = $samples->first();
        /** @var ServerMetric $last */
        $last = $samples->last();
        $seconds = $last->recorded_at->getTimestamp() - $first->recorded_at->getTimestamp();
        $rx = $tx = 0;
        $previous = null;

        foreach ($samples as $sample) {
            // A reset leaves the counter below its previous value: max(0, …) counts it as no traffic.
            if ($previous !== null) {
                $rx += max(0, $sample->net_rx_bytes - $previous->net_rx_bytes);
                $tx += max(0, $sample->net_tx_bytes - $previous->net_tx_bytes);
            }
            $previous = $sample;
        }

        return [
            'server_id' => $first->server_id,
            'resolution' => ServerMetricRollup::FIVE_MINUTES,
            'bucket_at' => self::floor($first->recorded_at, self::FIVE_MINUTES)->toDateTimeString(),
            'cpu_avg' => round((float) $samples->avg(fn (ServerMetric $m) => (float) $m->cpu_percent), 2),
            'cpu_max' => round((float) $samples->max(fn (ServerMetric $m) => (float) $m->cpu_percent), 2),
            'memory_used_avg_mb' => (int) round((float) $samples->avg('memory_used_mb')),
            'memory_total_mb' => (int) $samples->max('memory_total_mb'),
            'disk_used_gb' => (float) $last->disk_used_gb,
            'disk_total_gb' => (float) $last->disk_total_gb,
            'net_rx_bps' => $seconds > 0 ? (int) round($rx / $seconds) : 0,
            'net_tx_bps' => $seconds > 0 ? (int) round($tx / $seconds) : 0,
        ];
    }

    /**
     * @param  Collection<int, ServerMetricRollup>  $buckets  one server's 5-minute rollups in one hour, oldest first
     * @return array<string, mixed>
     */
    private static function fromRollups(Collection $buckets): array
    {
        /** @var ServerMetricRollup $first */
        $first = $buckets->first();
        /** @var ServerMetricRollup $last */
        $last = $buckets->last();

        return [
            'server_id' => $first->server_id,
            'resolution' => ServerMetricRollup::HOUR,
            'bucket_at' => self::floor($first->bucket_at, 3600)->toDateTimeString(),
            'cpu_avg' => round((float) $buckets->avg(fn (ServerMetricRollup $r) => (float) $r->cpu_avg), 2),
            'cpu_max' => round((float) $buckets->max(fn (ServerMetricRollup $r) => (float) $r->cpu_max), 2),
            'memory_used_avg_mb' => (int) round((float) $buckets->avg('memory_used_avg_mb')),
            'memory_total_mb' => (int) $buckets->max('memory_total_mb'),
            'disk_used_gb' => (float) $last->disk_used_gb,
            'disk_total_gb' => (float) $last->disk_total_gb,
            'net_rx_bps' => (int) round((float) $buckets->avg('net_rx_bps')),
            'net_tx_bps' => (int) round((float) $buckets->avg('net_tx_bps')),
        ];
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private static function upsert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            ServerMetricRollup::query()->upsert($chunk, ['server_id', 'resolution', 'bucket_at'], [
                'cpu_avg', 'cpu_max', 'memory_used_avg_mb', 'memory_total_mb', 'disk_used_gb', 'disk_total_gb', 'net_rx_bps', 'net_tx_bps',
            ]);
        }
    }

    public static function floor(CarbonInterface $at, int $seconds): CarbonInterface
    {
        return Date::createFromTimestamp(intdiv($at->getTimestamp(), $seconds) * $seconds);
    }
}
