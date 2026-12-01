<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Logs;

use App\Domains\Applications\Models\Application;
use App\Domains\Scheduling\Models\Worker;

/** Which log: a server-wide source, an app source, or one worker's log. */
final class LogTarget
{
    private function __construct(
        public readonly string $kind,
        public readonly string $source,
        public readonly ?Application $app = null,
        public readonly ?Worker $worker = null,
    ) {}

    public static function server(string $source): self
    {
        return new self('server', $source);
    }

    public static function app(Application $app, string $source): self
    {
        return new self('app', $source, app: $app);
    }

    public static function worker(Worker $worker): self
    {
        return new self('worker', 'worker', worker: $worker);
    }
}
