<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Logs;

use Carbon\CarbonInterface;

final class LogFilters
{
    public function __construct(
        public readonly int $lines = 200,
        public readonly string $level = 'all',
        public readonly string $search = '',
        public readonly ?CarbonInterface $since = null,
    ) {}
}
