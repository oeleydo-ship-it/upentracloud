<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;

/**
 * Turns an SSH failure into what the team should check, from what Upentra knows:
 * how the connection failed, the ports the agent says sshd listens on, and whether the
 * server was short of memory. Never blames memory without a sample showing it.
 */
final class SshTroubleshooter
{
    /** Memory use at or above this share of the total counts as "almost out of memory". */
    private const MEMORY_SHORT = 0.9;

    public function explain(Server $server, SshException $e): string
    {
        $port = $server->ssh_port;
        $reported = array_values(array_filter($server->sshd_ports ?? [], 'is_int'));
        $hints = [$e->getMessage()];

        if ($reported !== [] && ! in_array($port, $reported, true)) {
            $hints[] = 'The server says SSH listens on port '.implode(', ', $reported).", but Upentra connects on port {$port}. "
                ."Change the SSH port in the server's Settings, then deploy again.";
        } elseif ($e instanceof SshUnreachable && $e->reason === SshUnreachable::REFUSED) {
            $hints[] = "SSH isn't listening on port {$port}. If you moved SSH to another port, set that port in the server's Settings, then deploy again.";
        } elseif ($e instanceof SshUnreachable) {
            $hints[] = "Something is blocking the connection: a firewall (ufw or your cloud provider's), fail2ban banning Upentra, "
                ."or SSH moved to another port. Make sure port {$port} is open to Upentra, or set the right port in the server's Settings, then deploy again.";
        }

        if ($this->shortOfMemory($server)) {
            $hints[] = 'The server was also almost out of memory, and a server in that state often stops answering for a while.';
        }

        if (! $e instanceof SshUnreachable && count($hints) === 1) {
            $hints[] = "Upentra keeps checking it and will tell you when it's reachable; then deploy again.";
        }

        return implode(' ', $hints);
    }

    private function shortOfMemory(Server $server): bool
    {
        $latest = ServerMetric::query()
            ->where('server_id', $server->id)
            ->where('recorded_at', '>=', now()->subMinutes(15))
            ->latest('recorded_at')
            ->first(['memory_used_mb', 'memory_total_mb']);

        return $latest !== null && $latest->memory_total_mb > 0
            && $latest->memory_used_mb / $latest->memory_total_mb >= self::MEMORY_SHORT;
    }
}
