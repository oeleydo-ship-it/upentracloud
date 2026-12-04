<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health\Checks;

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\HealthCheck;

/**
 * Settings that are fine in development but unsafe in production: debug pages (which show
 * environment values), cookies sent over plain HTTP and unencrypted session payloads.
 * TRUSTED_PROXIES isn't checked: Nginx and PHP-FPM alone need none (docs/install/zero-downtime.md).
 * Horizon needs no check here: its gate only admits super admins (HorizonServiceProvider).
 */
final class ProductionConfigCheck implements HealthCheck
{
    public function name(): string
    {
        return 'Production config';
    }

    public function run(): CheckResult
    {
        $problems = $this->problems();

        if ($problems === []) {
            return CheckResult::ok('Production settings look right');
        }

        $summary = implode(' ', $problems);

        return config('app.debug') ? CheckResult::down($summary) : CheckResult::warning($summary);
    }

    /** @return list<string> one sentence per unsafe setting, naming the env key to change */
    public function problems(): array
    {
        if (config('app.env') !== 'production') {
            return [];
        }

        $problems = [];

        if (config('app.debug')) {
            $problems[] = 'APP_DEBUG is on: set APP_DEBUG=false.';
        }
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $problems[] = 'APP_URL isn\'t https: set it to the panel\'s https:// address.';
        }
        if (! config('session.secure')) {
            $problems[] = 'Session cookies can travel over plain HTTP: set SESSION_SECURE_COOKIE=true.';
        }
        if (! config('session.encrypt')) {
            $problems[] = 'Session data isn\'t encrypted: set SESSION_ENCRYPT=true.';
        }

        return $problems;
    }
}
