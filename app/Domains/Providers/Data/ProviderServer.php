<?php

declare(strict_types=1);

namespace App\Domains\Providers\Data;

use App\Domains\Providers\Enums\ProviderServerStatus;

final readonly class ProviderServer
{
    public function __construct(
        public string $id,
        public ProviderServerStatus $status,
        public ?string $ipv4 = null,
        public ?string $ipv6 = null,
    ) {}
}
