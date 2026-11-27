<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Models\Backup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RestoreBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $backupId) {}

    public function handle(): void
    {
        $backup = Backup::withoutTeamScope()->with(['destination', 'server', 'database'])->find($this->backupId);
        if ($backup === null || $backup->status !== 'completed') {
            return;
        }

        // Restore archive from $backup->storage_path onto $backup->server over SSH.
        $backup->touch();
    }
}
