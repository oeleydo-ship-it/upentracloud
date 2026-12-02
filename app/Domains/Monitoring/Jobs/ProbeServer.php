<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Services\ServerHealthAlerts;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Services\MemoryProbe;
use App\Domains\Ssh\Exceptions\HostKeyMismatch;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Checks a server over SSH when its agent goes quiet, and keeps trying servers marked
 * offline for missing heartbeats so they come back by themselves.
 *
 * A quiet agent alone no longer makes a server offline: a box busy pulling images or
 * short of memory often stops posting samples while it still answers SSH. So:
 *
 *  - SSH answers: the server is up. Its agent timer is restarted if it stopped, low memory
 *    raises an alert, and the failure count resets.
 *  - SSH fails (after retries with backoff inside the job): the count goes up. Only after
 *    FAILURES_BEFORE_OFFLINE checks in a row does the server go offline, and never while an
 *    app is installing or deploying on it; the team gets a "not responding" alert instead.
 *  - An offline server that answers is marked ready again and the team is told it recovered.
 *    Failed reconnects back off (1, 2, 4… up to 15 minutes between tries).
 */
final class ProbeServer implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const FAILURES_BEFORE_OFFLINE = 3;

    /** Pauses between SSH attempts within one check, in seconds. */
    public const RETRY_DELAYS = [5, 15];

    private const MAX_BACKOFF_MINUTES = 15;

    private const RECHECK_UP_MINUTES = 5;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 150;

    /** On the long SSH queue: a probe of a struggling server can take a minute and mustn't hold up metrics. */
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
        return "server-probe:failures:{$serverId}";
    }

    public static function nextAttemptKey(int $serverId): string
    {
        return "server-probe:next:{$serverId}";
    }

    /** Whether the last outcome's backoff allows another check now. */
    public static function due(int $serverId): bool
    {
        $next = Cache::get(self::nextAttemptKey($serverId));

        return ! is_int($next) || $next <= now()->getTimestamp();
    }

    /** An app is installing or deploying on this server right now. */
    public static function deploying(Server $server): bool
    {
        return Deployment::withoutTeamScope()
            ->whereIn('status', DeploymentStatus::stages())
            ->whereHas('application', fn ($q) => $q->withoutGlobalScopes()->where('server_id', $server->id))
            ->exists();
    }

    public function handle(MemoryProbe $probe, ServerHealthAlerts $alerts): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);

        if ($server === null) {
            return;
        }

        $reconnecting = $server->status === ServerStatus::Offline && $server->unreachable_since !== null;

        if ($server->status !== ServerStatus::Ready && ! $reconnecting) {
            return; // powered off in the panel, deleting, provisioning…: not ours to judge
        }

        $memory = false;

        foreach ([0, ...self::RETRY_DELAYS] as $delay) {
            if ($delay > 0) {
                Sleep::for($delay)->seconds();
            }

            try {
                $memory = $probe->read($server, restartAgent: $server->agent_token_hash !== null);
                break;
            } catch (HostKeyMismatch $e) {
                report($e); // a different machine answers: never treat that as "back online"
                break;
            } catch (SshException) {
                continue;
            }
        }

        if ($memory === false) {
            $reconnecting ? $this->stillDown($server) : $this->unreachable($server, $alerts);

            return;
        }

        Cache::forget(self::failuresKey($server->id));
        Cache::forget(self::nextAttemptKey($server->id));

        if ($memory !== null && $memory['free'] < MemoryProbe::CRITICAL_MB) {
            $alerts->lowMemory($server, $memory, "{$server->name} stopped reporting because it's almost out of memory.");
        } elseif ($memory !== null && $memory['free'] >= MemoryProbe::BUILD_HEADROOM_MB) {
            $alerts->memoryRecovered($server);
        }

        if ($reconnecting) {
            $this->reconnected($server, $alerts);

            return;
        }

        $alerts->responsive($server);
        // Up but its agent is quiet (a stalled timer, a broken agent): look again in a few minutes, not every minute.
        Cache::put(self::nextAttemptKey($server->id), now()->addMinutes(self::RECHECK_UP_MINUTES)->getTimestamp(), now()->addHour());
    }

    private function unreachable(Server $server, ServerHealthAlerts $alerts): void
    {
        $failures = (int) Cache::get(self::failuresKey($server->id), 0) + 1;
        Cache::put(self::failuresKey($server->id), $failures, now()->addMinutes(30));

        if (self::deploying($server)) {
            $alerts->unresponsive($server, "{$server->name} stopped answering while an app is installing. It may be out of memory. "
                ."It isn't marked offline while the install runs; Upentra keeps checking and will tell you if it doesn't come back.");

            return;
        }

        if ($failures < self::FAILURES_BEFORE_OFFLINE) {
            return;
        }

        try {
            $server->transitionTo(ServerStatus::Offline, "Not responding: no heartbeat and no SSH answer after {$failures} checks");
        } catch (StaleServerState) {
            return;
        }

        $server->forceFill(['unreachable_since' => now()])->save();
        Cache::forget(self::failuresKey($server->id));
        Cache::put(self::nextAttemptKey($server->id), now()->addMinute()->getTimestamp(), now()->addDay());
        $alerts->responsive($server); // superseded by the offline notice
        ServerWentOffline::dispatch($server->id);
    }

    private function stillDown(Server $server): void
    {
        $failures = (int) Cache::get(self::failuresKey($server->id), 0) + 1;
        Cache::put(self::failuresKey($server->id), $failures, now()->addDay());
        $minutes = min(self::MAX_BACKOFF_MINUTES, 2 ** min($failures, 4));
        Cache::put(self::nextAttemptKey($server->id), now()->addMinutes($minutes)->getTimestamp(), now()->addDay());
    }

    private function reconnected(Server $server, ServerHealthAlerts $alerts): void
    {
        try {
            $server->transitionTo(ServerStatus::Ready, 'Reconnected over SSH');
        } catch (StaleServerState) {
            return;
        }

        // last_seen_at moves too, so the next heartbeat check gives the agent time to report.
        $server->forceFill(['unreachable_since' => null, 'last_seen_at' => now()])->save();
        $alerts->responsive($server);
        ServerCameOnline::dispatch($server->id);
    }
}
