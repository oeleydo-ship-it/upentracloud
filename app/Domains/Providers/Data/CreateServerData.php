<?php

declare(strict_types=1);

namespace App\Domains\Providers\Data;

final readonly class CreateServerData
{
    /**
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public string $name,
        public string $region,
        public string $size,
        public string $userData,
        public array $labels = [],
        public ?string $publicKey = null,
        /** Provider image slug; null uses the driver's Ubuntu 24.04 image. */
        public ?string $image = null,
    ) {}
}
