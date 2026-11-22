<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;

/** Waits until we can log in over SSH with the server key (max 5 minutes). */
final class WaitForSsh extends ProvisioningStep
{
    public const LIMIT_MINUTES = 5;

    public int $tries = 40;

    protected function run(Server $server): void
    {
        if ($server->status !== ServerStatus::Connecting) {
            return;
        }

        if (app(SshService::class)->checkConnection($server)) {
            $server->transitionTo(ServerStatus::Provisioning, 'Connected over SSH');

            return;
        }

        if ($this->enteredCurrentStatusAt($server)->diffInMinutes(now()) >= self::LIMIT_MINUTES) {
            throw new ProvisioningFailed(
                "Couldn't connect over SSH within 5 minutes. Check port {$server->ssh_port} is open and the Upentra key is installed for root.",
            );
        }

        $this->release(15);
    }
}
