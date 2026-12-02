<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every minute: a ready server whose agent has reported before but not for 3 minutes is
 * checked over SSH (ProbeServer), and only goes offline once several checks in a row get
 * no answer, never while an app is installing on it. A server busy or short of memory
 * often stops posting samples but still answers; it stays ready and the team is warned.
 *
 * Servers marked offline for missing heartbeats (`unreachable_since`) are re-checked here
 * too, with backoff, so they come back by themselves when SSH answers again, not only when
 * the agent posts. One powered off in the panel has no `unreachable_since` and is left alone.
 *
 * A server also gets 3 minutes in its current status first (updated_at), so one just
 * powered on or reinstalled isn't judged before its agent has had a chance to report.
 *
 * Silence everywhere usually means Upentra stopped receiving samples (a deploy, the web
 * tier down, maintenance mode), not that every server died. So quiet servers aren't
 * checked when no sample has arrived for 90 s, and the check holds back when most servers
 * go quiet at once, logging a warning for operators instead of emailing every team.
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
        $this->reconnect();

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

        $quiet->select('id')->lazyById()->each(function (Server $server): void {
            if (ProbeServer::due($server->id)) {
                ProbeServer::dispatch($server->id);
            }
        });
    }

    /** Offline-for-heartbeats servers whose backoff is up get another SSH check. */
    private function reconnect(): void
    {
        Server::withoutTeamScope()
            ->where('status', ServerStatus::Offline)
            ->whereNotNull('unreachable_since')
            ->select('id')
            ->lazyById()
            ->each(function (Server $server): void {
                if (ProbeServer::due($server->id)) {
                    ProbeServer::dispatch($server->id);
                }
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
