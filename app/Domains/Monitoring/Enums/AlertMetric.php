<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Enums;

/** What an alert rule watches, read from the agent's raw samples in server_metrics. */
enum AlertMetric: string
{
    case Cpu = 'cpu';
    case Memory = 'memory';
    case Disk = 'disk';
    case Load = 'load';
    case Swap = 'swap';

    public function label(): string
    {
        return match ($this) {
            self::Cpu => 'CPU usage',
            self::Memory => 'Memory usage',
            self::Disk => 'Disk usage (/)',
            self::Load => 'Load average (1 min)',
            self::Swap => 'Swap usage',
        };
    }

    public function isPercent(): bool
    {
        return $this !== self::Load;
    }

    /** Highest threshold that makes sense: 100 for percentages, a generous load cap otherwise. */
    public function maxThreshold(): int
    {
        return $this->isPercent() ? 100 : 1000;
    }

    /**
     * SQL for the value of one sample. Samples that can't produce a value (no swap, older
     * agents) give NULL, which AVG ignores.
     */
    public function sampleExpression(): string
    {
        return match ($this) {
            self::Cpu => 'cpu_percent',
            self::Memory => 'CASE WHEN memory_total_mb > 0 THEN memory_used_mb * 100.0 / memory_total_mb END',
            self::Disk => 'CASE WHEN disk_total_gb > 0 THEN disk_used_gb * 100.0 / disk_total_gb END',
            self::Load => 'load1',
            self::Swap => 'CASE WHEN swap_total_mb > 0 THEN swap_used_mb * 100.0 / swap_total_mb END',
        };
    }

    public function format(float $value): string
    {
        return $this->isPercent() ? round($value).'%' : (string) round($value, 2);
    }
}
