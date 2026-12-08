<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Monitoring\Jobs\CheckSshPort;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Monitoring\Services\ServerHealthAlerts;
use App\Domains\Servers\Contracts\PortProbe;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\HostKeyMismatch;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use Illuminate\Support\Facades\Cache;

/**
 * Works out why Upentra can't reach a server over SSH, from the outside, and repairs what it
 * safely can. It tells apart:
 *
 *  - port_changed: SSH answers on another port with this server's own host key. Upentra
 *    switches to it. The pinned host key means it can never be another machine.
 *  - port_unconfirmed: SSH answers elsewhere, but no host key was ever saved to compare.
 *  - blocked: the agent reports, but the SSH port drops connections (firewall, ban).
 *  - not_listening: the port refuses: SSH isn't running there.
 *  - down: no agent reports and no SSH answer.
 *  - key_refused / host_key_changed / ok: SSH answers on the configured port.
 */
final class ConnectionDoctor
{
    /** Ports people commonly move SSH to, tried after the ones the agent reported. */
    public const CANDIDATE_PORTS = [22, 2222, 2200, 22222, 222, 8022, 10022, 2022];

    public function __construct(
        private readonly PortProbe $probe,
        private readonly SshService $ssh,
        private readonly ServerHealthAlerts $alerts,
    ) {}

    /**
     * @return array{verdict: string, title: string, message: string, steps: list<string>, checks: list<array{label: string, ok: bool|null, detail: string}>, port: int, repaired: bool}
     */
    public function diagnose(Server $server): array
    {
        $ip = (string) $server->ipv4;
        $port = $server->ssh_port;
        $agent = $this->agentReporting($server);
        $checks = [[
            'label' => 'Agent heartbeat',
            'ok' => $agent,
            'detail' => $server->last_seen_at === null
                ? 'The agent has never reported.'
                : ($agent ? 'Reporting (last seen '.$server->last_seen_at->diffForHumans().').' : 'Silent since '.$server->last_seen_at->diffForHumans().'.'),
        ]];

        $failure = $this->probe->check($ip, $port);

        if ($failure === null) {
            $checks[] = ['label' => "Port {$port}", 'ok' => true, 'detail' => 'Accepts connections.'];

            return $this->onOpenPort($server, $port, $checks);
        }

        $checks[] = ['label' => "Port {$port}", 'ok' => false, 'detail' => $failure === SshUnreachable::REFUSED ? 'Refused the connection.' : 'Timed out: packets are dropped.'];

        $moved = $this->findMovedPort($server);

        if ($moved !== null && $moved['confirmed']) {
            $this->switchPort($server, $moved['port']);
            $checks[] = ['label' => "Port {$moved['port']}", 'ok' => true, 'detail' => 'SSH answers with this server\'s host key.'];

            return $this->report('port_changed', "SSH moved to port {$moved['port']}",
                "SSH no longer answers on port {$port}, but this server answers on port {$moved['port']} with the same host key. Upentra now connects there.",
                [], $checks, $moved['port'], repaired: true);
        }

        if ($moved !== null) {
            $checks[] = ['label' => "Port {$moved['port']}", 'ok' => null, 'detail' => 'SSH answers, but there is no saved host key to confirm it is this server.'];

            return $this->report('port_unconfirmed', "SSH answers on port {$moved['port']}",
                "SSH doesn't answer on port {$port}, but something answers SSH on port {$moved['port']}. Upentra has no saved host key to prove it's this server, so it didn't switch.",
                ["If you moved SSH to port {$moved['port']}, set it under SSH port above."], $checks, $moved['port']);
        }

        if (! $agent && $failure !== SshUnreachable::REFUSED) {
            return $this->report('down', 'The server looks down',
                "The agent has stopped reporting and port {$port} doesn't answer. The server may be off, out of memory, or cut off from the network.",
                ["Check the server is running in your provider's console, and reboot it there if it's stuck."], $checks, $port);
        }

        if ($failure === SshUnreachable::REFUSED) {
            return $this->report('not_listening', "SSH isn't listening on port {$port}",
                "The server answers, but refuses connections on port {$port}: SSH is stopped or listens on another port Upentra couldn't find.",
                [
                    'On the server, see which port SSH uses: sshd -T | grep -i ^port',
                    'Start SSH if it stopped: systemctl restart ssh',
                    'Then set that port under SSH port above.',
                ], $checks, $port);
        }

        return $this->report('blocked', "Port {$port} is blocked",
            "The server is up (its agent reports), but connections to port {$port} are dropped before they reach SSH. A firewall or a ban is blocking Upentra.",
            [
                "Allow SSH in ufw: ufw allow {$port}/tcp",
                "Unban Upentra in fail2ban: fail2ban-client status sshd, then fail2ban-client set sshd unbanip <Upentra's IP>",
                "Check your cloud provider's firewall or security group allows TCP {$port} from Upentra.",
                'If you moved SSH to another port, set it under SSH port above.',
            ], $checks, $port);
    }

    /**
     * SSH answering on another port: the agent's reported ports first, then common ones.
     * Confirmed only when it serves the host key Upentra pinned for this server.
     *
     * @return array{port: int, confirmed: bool}|null
     */
    public function findMovedPort(Server $server): ?array
    {
        $ip = (string) $server->ipv4;
        $candidates = array_values(array_diff(
            array_unique([...array_filter($server->sshd_ports ?? [], 'is_int'), ...self::CANDIDATE_PORTS]),
            [$server->ssh_port],
        ));
        $unconfirmed = null;

        foreach ($this->probe->checkMany($ip, $candidates) as $port => $failure) {
            if ($failure !== null) {
                continue;
            }

            $key = $this->probe->hostKey($ip, $port);

            if ($key === null) {
                continue; // open, but not SSH
            }

            if ($server->host_key_fingerprint !== null && hash_equals($server->host_key_fingerprint, $key)) {
                return ['port' => $port, 'confirmed' => true];
            }

            if ($server->host_key_fingerprint === null) {
                $unconfirmed ??= ['port' => $port, 'confirmed' => false];
            }
        }

        return $unconfirmed;
    }

    /** Points Upentra at the port SSH moved to and forgets the failures counted on the old one. */
    public function switchPort(Server $server, int $port): void
    {
        $old = $server->ssh_port;
        $server->forceFill(['ssh_port' => $port, 'ssh_unreachable_since' => null, 'ssh_unreachable_reason' => null])->save();
        $server->events()->create([
            'from_status' => $server->status->value,
            'to_status' => $server->status->value,
            'message' => "SSH moved from port {$old} to {$port} (same host key): Upentra now connects there",
        ]);
        Cache::forget(CheckSshPort::failuresKey($server->id));
        Cache::forget(ProbeServer::failuresKey($server->id));
        Cache::forget(ProbeServer::nextAttemptKey($server->id));
        $this->alerts->sshReachable($server);
    }

    /**
     * @param  list<array{label: string, ok: bool|null, detail: string}>  $checks
     * @return array{verdict: string, title: string, message: string, steps: list<string>, checks: list<array{label: string, ok: bool|null, detail: string}>, port: int, repaired: bool}
     */
    private function onOpenPort(Server $server, int $port, array $checks): array
    {
        $key = $this->probe->hostKey((string) $server->ipv4, $port);

        if ($key === null) {
            $checks[] = ['label' => 'SSH', 'ok' => false, 'detail' => "Port {$port} is open but doesn't speak SSH."];

            return $this->report('not_listening', "Port {$port} isn't SSH",
                "Something answers on port {$port}, but it isn't SSH.",
                ['On the server, see which port SSH uses: sshd -T | grep -i ^port', 'Then set that port under SSH port above.'], $checks, $port);
        }

        if ($server->host_key_fingerprint !== null && ! hash_equals($server->host_key_fingerprint, $key)) {
            $checks[] = ['label' => 'Host key', 'ok' => false, 'detail' => 'Differs from the one Upentra saved.'];

            return $this->report('host_key_changed', 'A different machine answers',
                "Port {$port} answers with a different host key than the one Upentra saved. Either the server was reinstalled or its address now points to another machine. Upentra won't connect until this is resolved.",
                ['If you reinstalled the server, disconnect it from Upentra and connect it again.'], $checks, $port);
        }

        $checks[] = ['label' => 'Host key', 'ok' => true, 'detail' => 'Matches this server.'];

        try {
            $this->ssh->execute($server, 'true', timeout: 20);
        } catch (HostKeyMismatch) {
            return $this->report('host_key_changed', 'A different machine answers',
                "Port {$port} answers with a different host key than the one Upentra saved.", [], $checks, $port);
        } catch (SshException $e) {
            $checks[] = ['label' => 'Login', 'ok' => false, 'detail' => $e->getMessage()];

            return $this->report('key_refused', 'SSH refused the Upentra key',
                "SSH answers on port {$port}, but didn't let Upentra log in as root.",
                [
                    'Add the Upentra key back to /root/.ssh/authorized_keys (Configuration details shows it).',
                    'Make sure PermitRootLogin is prohibit-password or yes in /etc/ssh/sshd_config.',
                ], $checks, $port);
        }

        $checks[] = ['label' => 'Login', 'ok' => true, 'detail' => 'Upentra logged in as root.'];

        if ($server->ssh_unreachable_since !== null) {
            $server->forceFill(['ssh_unreachable_since' => null, 'ssh_unreachable_reason' => null])->save();
            Cache::forget(CheckSshPort::failuresKey($server->id));
            $this->alerts->sshReachable($server);
        }

        return $this->report('ok', 'Connected', "Upentra reaches this server over SSH on port {$port}.", [], $checks, $port);
    }

    private function agentReporting(Server $server): bool
    {
        return $server->last_seen_at !== null && $server->last_seen_at->gte(now()->subMinutes(CheckHeartbeats::MINUTES));
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array{label: string, ok: bool|null, detail: string}>  $checks
     * @return array{verdict: string, title: string, message: string, steps: list<string>, checks: list<array{label: string, ok: bool|null, detail: string}>, port: int, repaired: bool}
     */
    private function report(string $verdict, string $title, string $message, array $steps, array $checks, int $port, bool $repaired = false): array
    {
        return compact('verdict', 'title', 'message', 'steps', 'checks', 'port', 'repaired');
    }
}
