<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\ProviderManager;
use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;

/** Polls the provider until the VM is running and has a public IPv4 (10 minutes; longer for providers that
 * set servers up slowly, see ProviderType::provisioningTimeoutMinutes()). */
final class WaitForServerActive extends ProvisioningStep
{
    public const LIMIT_MINUTES = 10;

    /** Enough polls (at most one a minute) for the longest provider timeout. */
    public int $tries = 150;

    protected function run(Server $server): void
    {
        if ($server->status !== ServerStatus::WaitingForIp) {
            return;
        }

        $account = $server->providerAccount ?? throw new ProvisioningFailed('This server has no provider account.');

        try {
            $remote = app(ProviderManager::class)->for($account)->getServer((string) $server->provider_server_id);
        } catch (ProviderRateLimited $e) {
            $this->release($e->retryAfter);

            return;
        }

        if ($remote->status === ProviderServerStatus::Active && $remote->ipv4 !== null) {
            $server->forceFill(['ipv4' => $remote->ipv4, 'ipv6' => $remote->ipv6])->save();
            $server->transitionTo(ServerStatus::Connecting, "Server is up at {$remote->ipv4}");

            return;
        }

        $limit = $server->provider_type?->provisioningTimeoutMinutes() ?? self::LIMIT_MINUTES;

        if ($this->enteredCurrentStatusAt($server)->diffInMinutes(now()) >= $limit) {
            throw new ProvisioningFailed("The provider didn't start the server within {$limit} minutes.");
        }

        $this->release(min(15 * max(1, $this->attempts()), 60));
    }
}
