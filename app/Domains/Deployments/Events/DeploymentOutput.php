<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A chunk of live output from one stage of a deployment. */
final class DeploymentOutput implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $appUlid,
        public readonly string $deploymentUlid,
        public readonly string $stage,
        public readonly string $chunk,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("apps.{$this->appUlid}");
    }

    public function broadcastAs(): string
    {
        return 'DeploymentOutput';
    }
}
