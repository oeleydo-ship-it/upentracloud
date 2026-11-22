<?php

declare(strict_types=1);

namespace App\Domains\Monitoring;

use App\Domains\Monitoring\Buffers\InMemoryMetricsBuffer;
use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Buffers\RedisMetricsBuffer;
use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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

        // One sample every 30 s is expected; allow some slack, keyed per server.
        RateLimiter::for('agent', fn (Request $request) => Limit::perMinute(6)->by(
            'agent:'.substr((string) $request->bearerToken(), 0, 26),
        ));
    }
}
