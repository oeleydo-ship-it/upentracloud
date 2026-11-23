<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A ready server stopped sending heartbeats. Raised once per transition. */
final class ServerWentOffline
{
    use Dispatchable;

    public function __construct(public readonly int $serverId) {}
}
