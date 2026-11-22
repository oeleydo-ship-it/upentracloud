<?php

declare(strict_types=1);

namespace App\Domains\Providers\Data;

final readonly class ProviderRegion
{
    public function __construct(
        public string $slug,
        public string $name,
        public bool $available,
    ) {}
}
