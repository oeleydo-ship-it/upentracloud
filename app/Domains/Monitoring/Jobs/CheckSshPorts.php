<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;

/**
 * Every 5 minutes: checks that each ready server's SSH port accepts connections. The agent
 * posting metrics only proves the server is up; deploys, the terminal and files need SSH,
 * and a moved port, a firewall or fail2ban can cut that off while the agent keeps reporting.
 */
final class CheckSshPorts
{
    public function handle(): void
    {
        Server::withoutTeamScope()
            ->where('status', ServerStatus::Ready)
            ->whereNotNull('ipv4')
            ->select('id')
            ->lazyById()
            ->each(fn (Server $server) => CheckSshPort::dispatch($server->id));
    }
}
