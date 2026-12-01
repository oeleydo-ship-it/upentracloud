<?php

declare(strict_types=1);

namespace App\Domains\Monitoring;

use App\Domains\Monitoring\Buffers\InMemoryMetricsBuffer;
use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Buffers\RedisMetricsBuffer;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;

final class MonitoringServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(MetricsBuffer::class, fn () => config('monitoring.buffer') === 'memory'
            ? new InMemoryMetricsBuffer
            : new RedisMetricsBuffer);
    }

    public function boot(): void
    {
        parent::boot();

        // Offline/online already send their own notices, so these alerts stay silent.
        Event::listen(ServerWentOffline::class, function (ServerWentOffline $e): void {
            $server = Server::withoutTeamScope()->find($e->serverId);
            if ($server !== null) {
                app(AlertManager::class)->trigger($server, "offline:{$server->id}", [
                    'type' => Alert::TYPE_OFFLINE,
                    'severity' => AlertSeverity::Critical,
                    'title' => "{$server->name} is offline",
                    'message' => 'The agent stopped reporting.',
                ], notify: false);
            }
        });
        Event::listen(ServerCameOnline::class, fn (ServerCameOnline $e) => app(AlertManager::class)->resolve("offline:{$e->serverId}", notify: false));

        // One sample every 30 s is expected; allow some slack, keyed per server.
        RateLimiter::for('agent', fn (Request $request) => Limit::perMinute(6)->by(
            'agent:'.substr((string) $request->bearerToken(), 0, 26),
        ));
    }
}
