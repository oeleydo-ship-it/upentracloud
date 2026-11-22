<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Buffers;

/** Per-process buffer for tests (config monitoring.buffer = memory). */
final class InMemoryMetricsBuffer implements MetricsBuffer
{
    /** @var list<array<string, mixed>> */
    private array $samples = [];

    public function push(array $sample): void
    {
        $this->samples[] = $sample;
    }

    public function pop(int $max): array
    {
        $popped = array_slice($this->samples, 0, $max);
        $this->samples = array_slice($this->samples, $max);

        return $popped;
    }
}
