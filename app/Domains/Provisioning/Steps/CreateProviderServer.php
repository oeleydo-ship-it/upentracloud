<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\ProviderManager;
use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\DeleteProviderServer;
use App\Domains\Servers\Models\Server;
use Throwable;

/**
 * Asks the provider for the VM, without ever making two:
 *  - every VM carries the label upentra_server={ulid}, and before creating we look for
 *    one (a create that failed after the provider made the VM is adopted on retry);
 *  - create requests are never auto-retried at the HTTP level;
 *  - if the server was deleted while the create was in flight, the new VM is removed.
 */
final class CreateProviderServer extends ProvisioningStep
{
    public const LABEL = 'upentra_server';

    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    /** Provider-side name: unique per provider project even when teams reuse names. */
    public static function providerName(Server $server): string
    {
        return $server->name.'-'.strtolower(substr($server->ulid, -6));
    }

    protected function run(Server $server): void
    {
        if (in_array($server->status, [ServerStatus::Pending, ServerStatus::Failed], true)) {
            $server->transitionTo(ServerStatus::Creating, 'Asking the provider for a server');
        }

        if ($server->provider_server_id === null) {
            $account = $server->providerAccount ?? throw new ProvisioningFailed('This server has no provider account. Connect one and retry.');
            $publicKey = $server->sshKey->public_key ?? throw new ProvisioningFailed('This server has no key yet.');
            $provider = app(ProviderManager::class)->for($account);
            $label = strtolower($server->ulid);

            try {
                $remote = $provider->findByLabel(self::LABEL, $label) ?? $provider->createServer(new CreateServerData(
                    name: self::providerName($server),
                    region: (string) $server->region,
                    size: (string) $server->size,
                    userData: app(ScriptRenderer::class)->cloudInit($publicKey),
                    labels: [self::LABEL => $label],
                    publicKey: $publicKey,
                ));
            } catch (ProviderRateLimited $e) {
                $this->release($e->retryAfter);

                return;
            }

            // Store the id first, with a direct update that also works if the row was trashed meanwhile.
            Server::withoutTeamScope()->withTrashed()->whereKey($server->id)->update(['provider_server_id' => $remote->id]);
            $server->forceFill(['provider_server_id' => $remote->id])->syncOriginalAttribute('provider_server_id');

            if ($this->wasDeletedMeanwhile($server, $provider, $remote->id)) {
                return;
            }
        }

        if ($server->status === ServerStatus::Creating) {
            $server->transitionTo(ServerStatus::WaitingForIp, 'Waiting for the provider to start the server');
        }
    }

    private function wasDeletedMeanwhile(Server $server, CloudProvider $provider, string $remoteId): bool
    {
        $current = Server::withoutTeamScope()->withTrashed()->find($server->id);

        if ($current === null || $current->status === ServerStatus::Deleted) {
            try {
                $provider->deleteServer($remoteId);
            } catch (ProviderServerNotFound) {
                // Already gone.
            } catch (Throwable $e) {
                report($e);
            }

            return true;
        }

        if ($current->status === ServerStatus::Deleting) {
            DeleteProviderServer::dispatch($server->id);

            return true;
        }

        return false;
    }
}
