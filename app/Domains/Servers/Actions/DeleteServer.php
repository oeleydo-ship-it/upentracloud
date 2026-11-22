<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\DeleteProviderServer;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a provider server at the provider (queued), or disconnects a BYO server.
 * Either way Upentra gives up access: the server key and agent token are destroyed.
 * Authorization: ServerPolicy::manage.
 */
final class DeleteServer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SshService $ssh,
    ) {}

    /** @throws ValidationException */
    public function handle(Server $server): void
    {
        if (! $server->status->canTransitionTo(ServerStatus::Deleting)) {
            throw ValidationException::withMessages(['server' => 'This server is already being deleted.']);
        }

        $server->transitionTo(ServerStatus::Deleting, 'Deleting');
        $this->audit->record('server.deleted', $server, ['name' => $server->name, 'mode' => $server->mode->value]);

        if ($server->mode === ServerMode::Byo) {
            $this->removeAccess($server);
        }

        if ($server->provider_server_id === null) {
            self::finish($server);

            return;
        }

        DeleteProviderServer::dispatch($server->id);
    }

    public static function finish(Server $server): void
    {
        $server->transitionTo(ServerStatus::Deleted, 'Deleted');

        // Nothing should be able to reach this machine with Upentra's credentials any more.
        SshKey::query()->where('server_id', $server->id)->delete();
        $server->forceFill(['agent_token_hash' => null, 'byo_token_hash' => null])->save();
        $server->delete();
    }

    /**
     * Best effort: stop the agent and remove Upentra's key from the machine.
     * Apps and data on the server are left alone.
     */
    private function removeAccess(Server $server): void
    {
        $publicKey = $server->sshKey?->public_key;

        if ($publicKey === null || $server->ipv4 === null) {
            return;
        }

        $key = escapeshellarg(trim($publicKey));
        $script = implode('; ', [
            'systemctl disable --now upentra-agent.timer 2>/dev/null || true',
            'rm -f /etc/systemd/system/upentra-agent.service /etc/systemd/system/upentra-agent.timer /usr/local/bin/upentra-agent',
            'rm -rf /etc/upentra',
            'systemctl daemon-reload 2>/dev/null || true',
            "for f in /home/upentra/.ssh/authorized_keys /root/.ssh/authorized_keys; do [ -f \"\$f\" ] && { grep -vxF {$key} \"\$f\" > \"\$f.upentra\" || true; cat \"\$f.upentra\" > \"\$f\"; rm -f \"\$f.upentra\"; }; done",
        ]);

        try {
            $this->ssh->execute($server, $script, timeout: 30);
        } catch (SshException) {
            // Unreachable: the key is destroyed on our side regardless.
        }
    }
}
