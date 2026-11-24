<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health;

/** One dependency the platform needs, checked for the admin health page. */
interface HealthCheck
{
    public function name(): string;

    /** May throw; SystemHealth turns a throw into "down" without its message. */
    public function run(): CheckResult;
}
