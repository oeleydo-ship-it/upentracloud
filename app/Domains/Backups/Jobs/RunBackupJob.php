<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Services\BackupRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Runs one backup for real; see BackupRunner. Never retried: a retry would upload a second copy. */
class RunBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3700;

    public function __construct(public readonly int $backupId) {}

    public function handle(BackupRunner $runner): void
    {
        $backup = Backup::withoutTeamScope()->find($this->backupId);
        if ($backup === null || ! in_array($backup->status, ['pending', 'running'], true)) {
            return;
        }

        $runner->run($backup);
    }

    public function failed(?Throwable $e): void
    {
        Backup::withoutTeamScope()->whereKey($this->backupId)->whereIn('status', ['pending', 'running'])->update([
            'status' => 'failed',
            'failure_reason' => 'The backup job stopped unexpectedly'.($e !== null ? ': '.mb_substr($e->getMessage(), 0, 400) : '.'),
            'finished_at' => now(),
        ]);
    }
}
