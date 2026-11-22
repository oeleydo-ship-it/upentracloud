<?php

declare(strict_types=1);

namespace App\Domains\Servers\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A chunk of live output from a task running on a server. */
final class ServerTaskOutput implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $serverUlid,
        public readonly string $taskUlid,
        public readonly string $chunk,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("servers.{$this->serverUlid}");
    }

    public function broadcastAs(): string
    {
        return 'ServerTaskOutput';
    }
}
