<?php

declare(strict_types=1);

namespace App\Domains\Servers\Jobs;

use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Removes the VM at the provider, then marks the server deleted. A VM already gone counts as done. */
final class DeleteProviderServer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    public function __construct(public readonly int $serverId)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('provisioning');
    }

    public function handle(ProviderManager $providers): void
    {
        $server = Server::withoutTeamScope()->with('providerAccount')->find($this->serverId);

        if ($server === null || $server->status !== ServerStatus::Deleting) {
            return;
        }

        if ($server->providerAccount !== null && $server->provider_server_id !== null) {
            try {
                $providers->for($server->providerAccount)->deleteServer($server->provider_server_id);
            } catch (ProviderServerNotFound) {
                // Already gone at the provider.
            } catch (ProviderRateLimited $e) {
                $this->release($e->retryAfter);

                return;
            }
        }

        DeleteServer::finish($server);
    }

    public function failed(?Throwable $exception): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);

        if ($server !== null && $server->status === ServerStatus::Deleting) {
            $server->forceFill([
                'failed_step' => 'delete',
                'failure_reason' => "Couldn't delete the server at the provider. Try again, or remove it in the provider's console.",
            ])->save();
            $server->transitionTo(ServerStatus::Failed, $server->failure_reason);
        }
    }
}
