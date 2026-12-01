<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Services\BackupRestorer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Restores a verified backup on its server; see BackupRestorer. */
class RestoreBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3700;

    public function __construct(public readonly int $backupId) {}

    public function handle(BackupRestorer $restorer): void
    {
        $backup = Backup::withoutTeamScope()->find($this->backupId);
        if ($backup !== null) {
            $restorer->restore($backup);
        }
    }

    public function failed(?Throwable $e): void
    {
        Backup::withoutTeamScope()->whereKey($this->backupId)->where('restore_status', 'running')->update([
            'restore_status' => 'failed',
            'restore_message' => 'The restore job stopped unexpectedly'.($e !== null ? ': '.mb_substr($e->getMessage(), 0, 400) : '.'),
        ]);
    }
}
