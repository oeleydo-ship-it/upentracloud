<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;
use Illuminate\Support\Facades\Redis;

final class RedisCheck implements HealthCheck
{
    public function name(): string
    {
        return 'Redis';
    }

    public function run(): CheckResult
    {
        Redis::connection()->ping();

        return CheckResult::ok('Responding');
    }
}
