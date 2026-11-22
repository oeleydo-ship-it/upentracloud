<?php

declare(strict_types=1);

namespace App\Domains\SourceControl;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\SourceControl\Actions\RegisterGitHubHooks;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class SourceControlServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->afterResolving(CreateApplication::class, function (CreateApplication $create): void {
            $create->afterCreate($this->app->make(RegisterGitHubHooks::class));
        });
    }

    public function boot(): void
    {
        parent::boot();

        // GitHub delivers every customer's webhooks from shared IPs, so limit per app, not per IP.
        RateLimiter::for('github-webhooks', fn (Request $request) => Limit::perMinute(60)->by('github-webhook:'.(string) $request->route('ulid')));
    }
}
