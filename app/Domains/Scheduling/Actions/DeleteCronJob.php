<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Scheduling\Models\CronJob;
use App\Models\User;

final class DeleteCronJob
{
    public function __construct(
        private readonly SyncCrontab $sync,
        private readonly AuditLogger $audit,
    ) {}

    /** @return bool whether the server was updated */
    public function handle(CronJob $job, ?User $by = null): bool
    {
        $server = $job->server;
        $job->delete();
        $this->audit->record('cron_job.deleted', $job, ['expression' => $job->expression, 'command' => $job->command]);

        return $this->sync->handle($server, $by);
    }
}
