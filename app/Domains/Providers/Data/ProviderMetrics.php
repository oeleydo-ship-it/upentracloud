<?php

declare(strict_types=1);

namespace App\Domains\Providers\Data;

final readonly class ProviderMetrics
{
    public function __construct(
        public ?float $cpuPercent = null,
        public ?int $memoryUsedMb = null,
    ) {}
}
