<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;

final class MarkServerReady extends ProvisioningStep
{
    protected function run(Server $server): void
    {
        if ($server->status !== ServerStatus::Provisioning) {
            return;
        }

        $server->forceFill([
            'provisioned_at' => now(),
            'postgres_installed_at' => $server->postgres_installed_at ?? now(),
            // Provisioning installs Docker Engine.
            'docker_installed_at' => $server->docker_installed_at ?? now(),
            'failed_step' => null,
            'failure_reason' => null,
        ])->save();

        $server->transitionTo(ServerStatus::Ready, 'Server is ready');
    }
}
