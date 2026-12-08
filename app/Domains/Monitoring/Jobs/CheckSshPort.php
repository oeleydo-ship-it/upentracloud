<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Services\ServerHealthAlerts;
use App\Domains\Servers\Contracts\PortProbe;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\ConnectionDoctor;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * One TCP check of a server's SSH port. After FAILURES_BEFORE_FLAG failed checks in a row
 * the server is flagged "SSH unreachable" (it stays ready: the machine is up), the change is
 * recorded in its activity and the team is alerted. The first check that connects clears it.
 */
final class CheckSshPort implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const FAILURES_BEFORE_FLAG = 3;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $serverId)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('ssh');
    }

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public static function failuresKey(int $serverId): string
    {
        return "ssh-port:failures:{$serverId}";
    }

    public function handle(PortProbe $probe, ServerHealthAlerts $alerts, ConnectionDoctor $doctor): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);

        if ($server === null || $server->status !== ServerStatus::Ready || $server->ipv4 === null) {
            return;
        }

        $failure = $probe->check($server->ipv4, $server->ssh_port);

        if ($failure === null) {
            Cache::forget(self::failuresKey($server->id));
            $this->reachable($server, $alerts);

            return;
        }

        $failures = (int) Cache::get(self::failuresKey($server->id), 0) + 1;
        Cache::put(self::failuresKey($server->id), $failures, now()->addHour());

        if ($failures < self::FAILURES_BEFORE_FLAG) {
            return;
        }

        // SSH may simply have moved: follow it when another port serves this server's own host key.
        $moved = $doctor->findMovedPort($server);

        if ($moved !== null && $moved['confirmed']) {
            $doctor->switchPort($server, $moved['port']);

            return;
        }

        $this->unreachable($server, $failure, $alerts);
    }

    private function unreachable(Server $server, string $failure, ServerHealthAlerts $alerts): void
    {
        $port = $server->ssh_port;
        $reason = match ($failure) {
            SshUnreachable::REFUSED => "Port {$port} refused the connection: SSH isn't listening there. If SSH moved to another port, set it in Settings.",
            SshUnreachable::TIMEOUT => "Port {$port} timed out. Check the firewall (ufw, fail2ban or your provider's) or the SSH port in Settings.",
            default => "Port {$port} didn't accept a connection. Check the firewall or the SSH port in Settings.",
        };

        if ($server->ssh_unreachable_since === null) {
            $server->forceFill(['ssh_unreachable_since' => now(), 'ssh_unreachable_reason' => $reason])->save();
            $server->events()->create([
                'from_status' => $server->status->value,
                'to_status' => $server->status->value,
                'message' => 'SSH unreachable: '.lcfirst($reason),
            ]);
        } elseif ($server->ssh_unreachable_reason !== $reason) {
            $server->forceFill(['ssh_unreachable_reason' => $reason])->save();
        }

        $alerts->sshUnreachable($server, $reason);
    }

    private function reachable(Server $server, ServerHealthAlerts $alerts): void
    {
        if ($server->ssh_unreachable_since === null) {
            return;
        }

        $server->forceFill(['ssh_unreachable_since' => null, 'ssh_unreachable_reason' => null])->save();
        $server->events()->create([
            'from_status' => $server->status->value,
            'to_status' => $server->status->value,
            'message' => "SSH reachable again on port {$server->ssh_port}",
        ]);
        $alerts->sshReachable($server);
    }
}
