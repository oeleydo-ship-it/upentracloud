<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every minute: a ready server whose agent has reported before but not for 3 minutes
 * becomes offline. `unreachable_since` tells this apart from a server powered off in the
 * panel, so only these are brought back by their next metrics post.
 *
 * A server also gets 3 minutes in its current status first (updated_at), so one just
 * powered on or reinstalled isn't judged before its agent has had a chance to report.
 *
 * Silence everywhere usually means Upentra stopped receiving samples (a deploy, the web
 * tier down, maintenance mode), not that every server died. So the check does nothing
 * when no sample has arrived for 90 s, and holds back when most servers would go offline
 * at once, logging a warning for operators instead of emailing every team.
 */
final class CheckHeartbeats
{
    public const MINUTES = 3;

    public const LAST_INGEST = 'monitoring:last-ingest';

    private const INGEST_STALE_SECONDS = 90;

    /** With at least this many monitored servers, more than half going quiet at once is held back. */
    private const MASS_MIN_SERVERS = 5;

    public static function recordIngest(): void
    {
        Cache::put(self::LAST_INGEST, now()->getTimestamp(), now()->addHour());
    }

    public function handle(): void
    {
        $lastIngest = Cache::get(self::LAST_INGEST);

        if (! is_int($lastIngest) || $lastIngest < now()->subSeconds(self::INGEST_STALE_SECONDS)->getTimestamp()) {
            return;
        }

        $cutoff = now()->subMinutes(self::MINUTES);
        $quiet = $this->monitored()
            ->where('last_seen_at', '<', $cutoff)
            ->where('updated_at', '<', $cutoff);

        $monitored = $this->monitored()->count();
        $going = (clone $quiet)->count();

        if ($monitored >= self::MASS_MIN_SERVERS && $going * 2 > $monitored) {
            Log::warning("Heartbeat check held back: {$going} of {$monitored} servers stopped reporting at once.");

            return;
        }

        $quiet->lazyById()->each(function (Server $server): void {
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

    /** @return Builder<Server> ready servers with an agent that has reported before */
    private function monitored(): Builder
    {
        return Server::withoutTeamScope()
            ->where('status', ServerStatus::Ready)
            ->whereNotNull('agent_token_hash')
            ->whereNotNull('last_seen_at');
    }
}
