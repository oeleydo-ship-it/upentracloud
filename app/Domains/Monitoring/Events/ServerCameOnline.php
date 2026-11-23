<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A server marked offline for missing heartbeats reported again. Raised once per transition. */
final class ServerCameOnline
{
    use Dispatchable;

    public function __construct(public readonly int $serverId) {}
}
