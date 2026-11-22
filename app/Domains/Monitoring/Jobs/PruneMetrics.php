<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Servers\Models\ServerMetric;

/** Raw samples are kept 48 hours (spec §11); rollups arrive in phase 4. */
final class PruneMetrics
{
    public const KEEP_HOURS = 48;

    public function handle(): void
    {
        $cutoff = now()->subHours(self::KEEP_HOURS);

        do {
            $deleted = ServerMetric::query()->where('recorded_at', '<', $cutoff)->limit(10_000)->delete();
        } while ($deleted > 0);
    }
}
