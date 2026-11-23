<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;

/**
 * Every minute: a ready server whose agent has reported before but not for 3 minutes
 * becomes offline. `unreachable_since` tells this apart from a server powered off in the
 * panel, so only these are brought back by their next metrics post.
 *
 * A server also gets 3 minutes in its current status first (updated_at), so one just
 * powered on or reinstalled isn't judged before its agent has had a chance to report.
 */
final class CheckHeartbeats
{
    public const MINUTES = 3;

    public function handle(): void
    {
        $cutoff = now()->subMinutes(self::MINUTES);

        Server::withoutTeamScope()
            ->where('status', ServerStatus::Ready)
            ->whereNotNull('agent_token_hash')
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<', $cutoff)
            ->where('updated_at', '<', $cutoff)
            ->each(function (Server $server): void {
                try {
                    // Compare-and-set: a concurrent run (or a status change) makes this a no-op.
                    $server->transitionTo(ServerStatus::Offline, 'No heartbeat for 3 minutes');
                } catch (StaleServerState) {
                    return;
                }

                $server->forceFill(['unreachable_since' => now()])->save();
                ServerWentOffline::dispatch($server->id);
            });
    }
}
