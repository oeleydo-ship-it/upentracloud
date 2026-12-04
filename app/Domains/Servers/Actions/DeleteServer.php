<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\ManagedServerBilling;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Jobs\DeleteProviderServer;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Shared\Support\Shell;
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

        // Each app's free address is a DNS record pointing at this IP. Once the provider hands
        // the IP to someone else, a leftover record would let them serve that address.
        $apps = Application::withoutTeamScope()->where('server_id', $server->id)->count();

        if ($apps > 0) {
            throw ValidationException::withMessages(['server' => $apps === 1
                ? 'Delete the 1 app on this server first. Deleting an app also removes its DNS record.'
                : "Delete the {$apps} apps on this server first. Deleting an app also removes its DNS record."]);
        }

        // Stop billing first: if that fails the server stays, rather than being billed after it's gone.
        app(ManagedServerBilling::class)->cancel($server);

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

        $key = Shell::quote(trim($publicKey));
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
