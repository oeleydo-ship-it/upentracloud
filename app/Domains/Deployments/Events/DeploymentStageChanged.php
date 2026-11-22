<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A deployment stage moved (pending → running → done/failed/skipped). */
final class DeploymentStageChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $appUlid,
        public readonly string $deploymentUlid,
        public readonly string $stage,
        public readonly string $status,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("apps.{$this->appUlid}");
    }

    public function broadcastAs(): string
    {
        return 'DeploymentStageChanged';
    }
}
