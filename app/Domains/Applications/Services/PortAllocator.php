<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use RuntimeException;

/**
 * Two adjacent free ports (blue/green) in 3000–3999 on a server. Call inside a
 * transaction: the server row is locked so concurrent creates can't pick the same ports.
 */
final class PortAllocator
{
    public const FIRST = 3000;

    public const LAST = 3999;

    /** @return array{int, int} */
    public function allocate(Server $server): array
    {
        Server::withoutTeamScope()->whereKey($server->id)->lockForUpdate()->first();

        $used = Application::withoutTeamScope()
            ->where('server_id', $server->id)
            ->get(['port_blue', 'port_green'])
            ->flatMap(fn (Application $a) => [$a->port_blue, $a->port_green])
            ->filter()
            ->flip();

        for ($port = self::FIRST; $port < self::LAST; $port += 2) {
            if (! $used->has($port) && ! $used->has($port + 1)) {
                return [$port, $port + 1];
            }
        }

        throw new RuntimeException('This server has no free app ports left.');
    }
}
