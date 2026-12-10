<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Jobs;

use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityState;

/**
 * Daily: scans and security changes are kept 180 days, resolved findings a year. The scan
 * an app's current score came from is always kept. Open and ignored findings are never pruned.
 */
final class PruneSecurityHistory
{
    public const HISTORY_DAYS = 180;

    public const RESOLVED_DAYS = 365;

    public function handle(): void
    {
        $cutoff = now()->subDays(self::HISTORY_DAYS);
        $keep = WpSecurityState::withoutTeamScope()->whereNotNull('last_scan_id')->pluck('last_scan_id')->all();

        do {
            $deleted = WpSecurityScan::withoutTeamScope()->where('created_at', '<', $cutoff)
                ->whereNotIn('status', ScanStatus::activeValues())
                ->whereNotIn('id', $keep)->limit(1000)->delete();
        } while ($deleted > 0);

        do {
            $deleted = WpSecurityAction::withoutTeamScope()->where('created_at', '<', $cutoff)
                ->whereNotIn('status', [ActionStatus::Queued->value, ActionStatus::Running->value])->limit(1000)->delete();
        } while ($deleted > 0);

        do {
            $deleted = WpSecurityFinding::withoutTeamScope()->where('status', FindingStatus::Resolved->value)
                ->where('resolved_at', '<', now()->subDays(self::RESOLVED_DAYS))->limit(1000)->delete();
        } while ($deleted > 0);
    }
}
