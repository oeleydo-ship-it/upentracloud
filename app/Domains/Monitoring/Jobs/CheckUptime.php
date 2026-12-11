<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Servers\Enums\ServerStatus;

/**
 * Every 5 minutes: queues an uptime check of every verified address of an app that is
 * live: deployed successfully at least once, not in maintenance mode, on a ready server
 * (a server that is down already raises its own alert). A free address switched off with
 * "Disable Upentra Preview URL" answers 404 on purpose, so it isn't checked.
 */
final class CheckUptime
{
    public function handle(): void
    {
        PreviewUrl::withoutHidden(Domain::withoutGlobalScopes())
            ->whereNotNull('verified_at')
            ->whereHas('application', fn ($app) => $app
                ->where('maintenance_mode', false)
                ->whereHas('deployments', fn ($d) => $d->withoutGlobalScopes()->where('status', DeploymentStatus::Completed))
                ->whereHas('server', fn ($s) => $s->withoutGlobalScopes()->where('status', ServerStatus::Ready)))
            ->select('id')
            ->lazyById()
            ->each(fn (Domain $domain) => CheckDomainUptime::dispatch($domain->id));
    }
}
