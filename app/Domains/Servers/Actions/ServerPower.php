<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Validation\ValidationException;

/**
 * Reboot and power controls. Provider servers go through the provider API;
 * BYO servers can only be rebooted, over SSH. Authorization: ServerPolicy::manage.
 */
final class ServerPower
{
    public function __construct(
        private readonly ProviderManager $providers,
        private readonly SshService $ssh,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function reboot(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Ready, ServerStatus::Offline]);

        if ($server->provider_server_id === null) {
            try {
                $this->ssh->execute($server, 'shutdown -r now', timeout: 30);
            } catch (SshException) {
                // The connection often drops as the machine goes down.
            }
        } else {
            $this->provider($server)->reboot($server->provider_server_id);
        }

        $this->audit->record('server.rebooted', $server);
    }

    /** @throws ValidationException */
    public function powerOff(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Ready]);
        $this->provider($server)->powerOff((string) $server->provider_server_id);
        $server->transitionTo(ServerStatus::Offline, 'Powered off');
        $this->audit->record('server.powered_off', $server);
    }

    /** @throws ValidationException */
    public function powerOn(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Offline]);
        $this->provider($server)->powerOn((string) $server->provider_server_id);
        $server->transitionTo(ServerStatus::Ready, 'Powered on');
        $this->audit->record('server.powered_on', $server);
    }

    /** @throws ValidationException */
    private function provider(Server $server): CloudProvider
    {
        $account = $server->providerAccount;

        if ($server->provider_server_id === null || $account === null) {
            throw ValidationException::withMessages(['server' => 'Power controls need a provider. Reboot works over SSH.']);
        }

        return $this->providers->for($account);
    }

    /**
     * @param  list<ServerStatus>  $allowed
     *
     * @throws ValidationException
     */
    private function ensureStatus(Server $server, array $allowed): void
    {
        if (! in_array($server->status, $allowed, true)) {
            throw ValidationException::withMessages(['server' => "That isn't possible while the server is {$server->status->label()}."]);
        }
    }
}
