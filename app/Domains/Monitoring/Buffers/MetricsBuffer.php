<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Buffers;

/**
 * Holds incoming metric samples until FlushMetrics bulk-inserts them, so ingest
 * stays one cheap write per request (spec §11: 50k servers × every 30 s).
 */
interface MetricsBuffer
{
    /** @param  array<string, mixed>  $sample */
    public function push(array $sample): void;

    /** @return list<array<string, mixed>> up to $max samples, oldest first, removed from the buffer */
    public function pop(int $max): array;
}
