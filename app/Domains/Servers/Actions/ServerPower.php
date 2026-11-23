<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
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
            $this->call(fn () => $this->provider($server)->reboot((string) $server->provider_server_id));
        }

        $this->audit->record('server.rebooted', $server);
    }

    /** @throws ValidationException */
    public function powerOff(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Ready]);
        $this->call(fn () => $this->provider($server)->powerOff((string) $server->provider_server_id));
        $server->transitionTo(ServerStatus::Offline, 'Powered off');
        // A deliberate power-off: a late metrics post must not bring it back.
        $server->forceFill(['unreachable_since' => null])->save();
        $this->audit->record('server.powered_off', $server);
    }

    /** @throws ValidationException */
    public function powerOn(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Offline]);
        $this->call(fn () => $this->provider($server)->powerOn((string) $server->provider_server_id));
        $server->transitionTo(ServerStatus::Ready, 'Powered on');
        $server->forceFill(['unreachable_since' => null])->save();
        $this->audit->record('server.powered_on', $server);
    }

    /**
     * Provider failures (rate limits, outages, a VM gone) become a message on the page.
     *
     * @throws ValidationException
     */
    private function call(callable $action): void
    {
        try {
            $action();
        } catch (ProviderException $e) {
            throw ValidationException::withMessages(['server' => $e->getMessage()]);
        }
    }

    /**
     * Unpaid bills (dunning): powers a managed server off at the provider and marks it
     * suspended. A powered-off-by-billing server is never revived by a late heartbeat.
     *
     * @throws ValidationException
     */
    public function suspend(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Ready, ServerStatus::Offline]);
        $this->call(fn () => $this->provider($server)->powerOff((string) $server->provider_server_id));
        $server->transitionTo(ServerStatus::Suspended, 'Suspended: unpaid invoice');
        $server->forceFill(['unreachable_since' => null])->save();
        $this->audit->record('server.suspended', $server, team: Team::query()->find($server->team_id));
    }

    /** @throws ValidationException */
    public function resume(Server $server): void
    {
        $this->ensureStatus($server, [ServerStatus::Suspended]);
        $this->call(fn () => $this->provider($server)->powerOn((string) $server->provider_server_id));
        $server->transitionTo(ServerStatus::Ready, 'Resumed: invoice paid');
        $this->audit->record('server.resumed', $server, team: Team::query()->find($server->team_id));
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
