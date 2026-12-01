<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Models\ServerMetric;

/** Retention (spec §11): raw samples 48 hours, 5-minute rollups 30 days, hourly rollups a year. */
final class PruneMetrics
{
    public const KEEP_HOURS = 48;

    public const KEEP_ALERT_DAYS = 90;

    public function handle(): void
    {
        $cutoff = now()->subHours(self::KEEP_HOURS);

        do {
            $deleted = ServerMetric::query()->where('recorded_at', '<', $cutoff)->limit(10_000)->delete();
        } while ($deleted > 0);

        foreach ([ServerMetricRollup::FIVE_MINUTES => now()->subDays(30), ServerMetricRollup::HOUR => now()->subYear()] as $resolution => $before) {
            do {
                $deleted = ServerMetricRollup::query()->where('resolution', $resolution)->where('bucket_at', '<', $before)->limit(10_000)->delete();
            } while ($deleted > 0);
        }

        // Alert history: resolved alerts are kept for KEEP_ALERT_DAYS.
        do {
            $deleted = Alert::withoutTeamScope()->where('status', AlertStatus::Resolved)
                ->where('resolved_at', '<', now()->subDays(self::KEEP_ALERT_DAYS))->limit(10_000)->delete();
        } while ($deleted > 0);
    }
}
