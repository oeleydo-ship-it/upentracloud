<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Backups\Services\S3Client;
use Illuminate\Support\Facades\Log;

/**
 * Enqueues backups for active schedules that are due, and applies retention: an expired
 * backup's object is deleted from the bucket first; the row goes only once that worked,
 * so a failed delete is retried on the next run instead of leaving an orphaned archive.
 */
final class RunScheduledBackups
{
    public function handle(S3Client $storage): void
    {
        $schedules = BackupSchedule::withoutTeamScope()->with('destination')->where('is_active', true)->get();

        foreach ($schedules as $schedule) {
            if ($this->isDue($schedule)) {
                $backup = self::fromSchedule($schedule);

                $schedule->forceFill(['last_run_at' => now()])->save();
                RunBackupJob::dispatch($backup->id);
            }

            $this->prune($schedule, $storage);
        }
    }

    public static function fromSchedule(BackupSchedule $schedule): Backup
    {
        return Backup::withoutTeamScope()->create([
            'team_id' => $schedule->team_id,
            'backup_schedule_id' => $schedule->id,
            'backup_destination_id' => $schedule->backup_destination_id,
            'server_id' => $schedule->server_id,
            'database_instance_id' => $schedule->database_instance_id,
            'kind' => $schedule->database_instance_id !== null ? 'database' : 'files',
            'encrypted' => $schedule->encrypt,
            'status' => 'pending',
        ]);
    }

    private function prune(BackupSchedule $schedule, S3Client $storage): void
    {
        $expired = Backup::withoutTeamScope()
            ->where('backup_schedule_id', $schedule->id)
            ->where('created_at', '<', now()->subDays($schedule->retention_days))
            ->whereNotIn('status', ['pending', 'running'])
            ->get();

        foreach ($expired as $backup) {
            if ($backup->storage_path !== null) {
                try {
                    $storage->delete($schedule->destination, $backup->storage_path);
                } catch (StorageException $e) {
                    Log::warning('Could not delete an expired backup from its bucket; will retry.', [
                        'backup' => $backup->ulid,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }
            }

            $backup->delete();
        }
    }

    private function isDue(BackupSchedule $schedule): bool
    {
        if ($schedule->last_run_at === null) {
            return true;
        }

        return match ($schedule->frequency) {
            'hourly' => $schedule->last_run_at->lte(now()->subHour()),
            'weekly' => $schedule->last_run_at->lte(now()->subWeek()),
            default => $schedule->last_run_at->lte(now()->subDay()),
        };
    }
}
