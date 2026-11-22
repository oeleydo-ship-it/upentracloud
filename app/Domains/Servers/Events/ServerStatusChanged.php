<?php

declare(strict_types=1);

namespace App\Domains\Servers\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Broadcast to `private-servers.{ulid}` so the server page updates live.
 * Carries only public identifiers, never secrets.
 */
final class ServerStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $serverUlid,
        public readonly string $status,
        public readonly ?string $failedStep = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("servers.{$this->serverUlid}");
    }

    public function broadcastAs(): string
    {
        return 'ServerStatusChanged';
    }
}
