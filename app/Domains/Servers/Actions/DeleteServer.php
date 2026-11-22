<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\DeleteProviderServer;
use App\Domains\Servers\Models\Server;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a provider server at the provider (queued), or disconnects a BYO server
 * (nothing on the machine is touched). Authorization: ServerPolicy::manage.
 */
final class DeleteServer
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws ValidationException */
    public function handle(Server $server): void
    {
        if (! $server->status->canTransitionTo(ServerStatus::Deleting)) {
            throw ValidationException::withMessages(['server' => 'This server is already being deleted.']);
        }

        $server->transitionTo(ServerStatus::Deleting, 'Deleting');
        $this->audit->record('server.deleted', $server, ['name' => $server->name, 'mode' => $server->mode->value]);

        if ($server->provider_server_id === null) {
            self::finish($server);

            return;
        }

        DeleteProviderServer::dispatch($server->id);
    }

    public static function finish(Server $server): void
    {
        $server->transitionTo(ServerStatus::Deleted, 'Deleted');
        $server->delete();
    }
}
