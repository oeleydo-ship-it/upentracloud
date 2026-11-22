<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Servers\Models\ServerMetric;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Moves buffered samples into server_metrics with bulk inserts (up to 5,000 per run).
 * If a batch is rejected, its rows are inserted one by one so a single bad sample
 * only drops itself, never other servers' data.
 */
final class FlushMetrics
{
    public const BATCH = 5000;

    public function handle(MetricsBuffer $buffer): void
    {
        foreach (array_chunk($buffer->pop(self::BATCH), 1000) as $chunk) {
            try {
                ServerMetric::query()->insert($chunk);
            } catch (QueryException) {
                $this->insertOneByOne($chunk);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertOneByOne(array $rows): void
    {
        foreach ($rows as $row) {
            try {
                ServerMetric::query()->insert($row);
            } catch (QueryException $e) {
                Log::warning('Dropped a metrics sample the database rejected.', [
                    'server_id' => $row['server_id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
