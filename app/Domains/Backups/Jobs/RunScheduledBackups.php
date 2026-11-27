<?php

declare(strict_types=1);

namespace App\Domains\Backups\Jobs;

use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupSchedule;

/**
 * Enqueues backups for active schedules that are due and prunes expired backup records.
 */
final class RunScheduledBackups
{
    public function handle(): void
    {
        $schedules = BackupSchedule::withoutTeamScope()
            ->where('is_active', true)
            ->get();

        foreach ($schedules as $schedule) {
            if ($this->isDue($schedule)) {
                $backup = Backup::withoutTeamScope()->create([
                    'team_id' => $schedule->team_id,
                    'backup_schedule_id' => $schedule->id,
                    'backup_destination_id' => $schedule->backup_destination_id,
                    'server_id' => $schedule->server_id,
                    'database_instance_id' => $schedule->database_instance_id,
                    'status' => 'pending',
                ]);

                $schedule->forceFill(['last_run_at' => now()])->save();
                RunBackupJob::dispatch($backup->id);
            }

            Backup::withoutTeamScope()
                ->where('backup_schedule_id', $schedule->id)
                ->where('created_at', '<', now()->subDays($schedule->retention_days))
                ->delete();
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
