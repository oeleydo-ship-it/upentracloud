<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/** The scheduler writes a heartbeat every minute (routes/console.php); stale means it stopped. */
final class SchedulerCheck implements HealthCheck
{
    public const KEY = 'platform:scheduler-heartbeat';

    public const STALE_SECONDS = 180;

    public static function beat(): void
    {
        Cache::forever(self::KEY, Date::now()->toIso8601String());
    }

    public function name(): string
    {
        return 'Scheduler';
    }

    public function run(): CheckResult
    {
        $last = Cache::get(self::KEY);

        if (! is_string($last)) {
            return CheckResult::down('No scheduler run recorded yet');
        }

        $at = Date::parse($last);
        $ago = (int) $at->diffInSeconds(Date::now(), true);

        return $ago > self::STALE_SECONDS
            ? CheckResult::down('No scheduler run since '.$at->utc()->format('M j, H:i').' UTC')
            : CheckResult::ok("Ran {$ago} s ago");
    }
}
