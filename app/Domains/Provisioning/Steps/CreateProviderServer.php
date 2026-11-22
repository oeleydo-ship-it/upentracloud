<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\ProviderManager;
use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;

/**
 * Asks the provider for the VM. Idempotent: once a provider id is stored it never
 * creates again, so retries and duplicate deliveries can't make a second VM.
 */
final class CreateProviderServer extends ProvisioningStep
{
    public int $tries = 5;

    protected function run(Server $server): void
    {
        if (in_array($server->status, [ServerStatus::Pending, ServerStatus::Failed], true)) {
            $server->transitionTo(ServerStatus::Creating, 'Asking the provider for a server');
        }

        if ($server->provider_server_id === null) {
            $account = $server->providerAccount ?? throw new ProvisioningFailed('This server has no provider account. Connect one and retry.');
            $publicKey = $server->sshKey->public_key ?? throw new ProvisioningFailed('This server has no key yet.');

            try {
                $created = app(ProviderManager::class)->for($account)->createServer(new CreateServerData(
                    name: $server->name,
                    region: (string) $server->region,
                    size: (string) $server->size,
                    userData: app(ScriptRenderer::class)->cloudInit($publicKey),
                    labels: ['upentra_server' => strtolower($server->ulid)],
                ));
            } catch (ProviderRateLimited $e) {
                $this->release($e->retryAfter);

                return;
            }

            // Store the id before anything else can fail.
            $server->forceFill(['provider_server_id' => $created->id])->save();
        }

        if ($server->status === ServerStatus::Creating) {
            $server->transitionTo(ServerStatus::WaitingForIp, 'Waiting for the provider to start the server');
        }
    }
}
