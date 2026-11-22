<?php

declare(strict_types=1);

namespace App\Domains\Providers\Data;

/** Provider cost; prices are decimal strings to avoid float rounding. */
final readonly class ProviderSize
{
    /**
     * @param  list<string>  $regions
     */
    public function __construct(
        public string $slug,
        public string $name,
        public int $cpus,
        public int $memoryMb,
        public int $diskGb,
        public string $priceHourly,
        public string $priceMonthly,
        public string $currency,
        public array $regions,
        public bool $available = true,
    ) {}
}
