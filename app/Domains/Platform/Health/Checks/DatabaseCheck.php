<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;
use Illuminate\Support\Facades\DB;

final class DatabaseCheck implements HealthCheck
{
    public function name(): string
    {
        return 'Database';
    }

    public function run(): CheckResult
    {
        DB::select('select 1');

        return CheckResult::ok('Responding');
    }
}
