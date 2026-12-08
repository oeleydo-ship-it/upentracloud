<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Models\UptimeCheck;

/** Daily: uptime checks are kept 30 days, enough for the 30-day uptime figure. */
final class PruneUptimeChecks
{
    public const DAYS = 30;

    public function handle(): void
    {
        do {
            $deleted = UptimeCheck::query()->where('checked_at', '<', now()->subDays(self::DAYS))->limit(5000)->delete();
        } while ($deleted > 0);
    }
}
