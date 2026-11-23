<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;

/**
 * Pushes the server's cron jobs to its `upentra` crontab. The stored jobs are the
 * desired state; a failed push marks the server out of sync until a retry succeeds.
 */
final class SyncCrontab
{
    public const BEGIN = '# BEGIN UPENTRA';

    public const END = '# END UPENTRA';

    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ScriptRenderer $scripts,
    ) {}

    public function handle(Server $server, ?User $by = null): bool
    {
        $script = $this->scripts->render('scheduling.sync-crontab', ['block' => base64_encode(self::block($server))]);

        try {
            $synced = $this->tasks->run($server, 'Update crontab', $script, $by, 120)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);
            $synced = false;
        }

        $server->forceFill(['crontab_out_of_sync_at' => $synced ? null : ($server->crontab_out_of_sync_at ?? now())])->save();

        return $synced;
    }

    /** The managed block, or an empty string when the server has no jobs. */
    public static function block(Server $server): string
    {
        $lines = CronJob::withoutTeamScope()->where('server_id', $server->id)->orderBy('id')->get()
            // Cron turns an unescaped % into a line break, so it is always escaped.
            ->map(fn (CronJob $job) => $job->expression.' '.str_replace('%', '\%', $job->command));

        return $lines->isEmpty() ? '' : implode("\n", [self::BEGIN, ...$lines, self::END]);
    }
}
