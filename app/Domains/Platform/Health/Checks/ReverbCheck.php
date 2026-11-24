<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;

/** Can the app reach Reverb the way it broadcasts to it? */
final class ReverbCheck implements HealthCheck
{
    public function name(): string
    {
        return 'Reverb';
    }

    public function run(): CheckResult
    {
        $host = (string) config('broadcasting.connections.reverb.options.host');
        $port = (int) config('broadcasting.connections.reverb.options.port');

        if ($host === '' || $port === 0) {
            return CheckResult::warning("Reverb isn't configured");
        }

        $socket = @fsockopen($host, $port, $errno, $errstr, 2.0);

        if ($socket === false) {
            return CheckResult::down("Can't reach Reverb at {$host}:{$port}");
        }

        fclose($socket);

        return CheckResult::ok("Reachable at {$host}:{$port}");
    }
}
