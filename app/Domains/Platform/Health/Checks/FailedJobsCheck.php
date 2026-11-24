<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;
use Illuminate\Support\Facades\DB;

final class FailedJobsCheck implements HealthCheck
{
    public function name(): string
    {
        return 'Failed jobs';
    }

    public function run(): CheckResult
    {
        $count = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();

        return match (true) {
            $count === 0 => CheckResult::ok('None in 24 h'),
            $count < 10 => CheckResult::warning("{$count} failed in 24 h"),
            default => CheckResult::down("{$count} failed in 24 h"),
        };
    }
}
