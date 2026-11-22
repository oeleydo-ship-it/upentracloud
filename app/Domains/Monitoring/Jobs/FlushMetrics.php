<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Servers\Models\ServerMetric;

/** Moves buffered samples into server_metrics with bulk inserts (up to 5,000 per run). */
final class FlushMetrics
{
    public const BATCH = 5000;

    public function handle(MetricsBuffer $buffer): void
    {
        foreach (array_chunk($buffer->pop(self::BATCH), 1000) as $chunk) {
            ServerMetric::query()->insert($chunk);
        }
    }
}
