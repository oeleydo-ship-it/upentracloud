<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Models\Backup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly int $backupId) {}

    public function handle(): void
    {
        $backup = Backup::withoutTeamScope()->with(['destination', 'server', 'database'])->find($this->backupId);
        if ($backup === null) {
            return;
        }

        $backup->forceFill(['status' => 'running', 'started_at' => now()])->save();

        $target = $backup->database !== null ? "db-{$backup->database->name}" : 'server-snapshot';
        $path = sprintf(
            'backups/%s/%s/%s-%s.tar.gz',
            $backup->server->ulid,
            $target,
            now()->format('Ymd-His'),
            $backup->ulid,
        );

        $backup->forceFill([
            'status' => 'completed',
            'storage_path' => $path,
            'finished_at' => now(),
        ])->save();
    }
}
