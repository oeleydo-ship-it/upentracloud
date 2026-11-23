<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;

/**
 * Pushes the server's workers to Supervisor. The stored workers are the desired state;
 * a failed push marks the server out of sync until a retry succeeds.
 */
final class SyncWorkers
{
    public const CONF_DIR = '/etc/supervisor/conf.d';

    public function __construct(
        private readonly TaskRunner $tasks,
        private readonly ScriptRenderer $scripts,
    ) {}

    public function handle(Server $server, ?User $by = null): bool
    {
        $script = $this->scripts->render('scheduling.sync-workers', self::scriptData($server));

        try {
            $synced = $this->tasks->run($server, 'Update queue workers', $script, $by, 120)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);
            $synced = false;
        }

        $server->forceFill(['workers_out_of_sync_at' => $synced ? null : ($server->workers_out_of_sync_at ?? now())])->save();

        return $synced;
    }

    /**
     * @return array{confDir: string, files: array<string, string>, keep: string}
     */
    public static function scriptData(Server $server): array
    {
        $files = [];
        foreach (Worker::withoutTeamScope()->where('server_id', $server->id)->orderBy('id')->get() as $worker) {
            $files["{$worker->programName()}.conf"] = base64_encode(self::ini($worker));
        }

        return ['confDir' => self::CONF_DIR, 'files' => $files, 'keep' => ' '.implode(' ', array_keys($files)).' '];
    }

    /**
     * The worker's program section. Commands can't contain line breaks (checked when saved)
     * and `%` is doubled because Supervisor expands %(name)s expressions.
     */
    public static function ini(Worker $worker): string
    {
        return implode("\n", [
            "[program:{$worker->programName()}]",
            'command='.str_replace('%', '%%', $worker->command),
            "directory={$worker->directory}",
            'user=upentra',
            'umask=002',
            'environment=HOME="/home/upentra",USER="upentra"',
            "numprocs={$worker->processes}",
            'process_name=%(program_name)s_%(process_num)02d',
            'autostart=true',
            'autorestart=true',
            'stopasgroup=true',
            'killasgroup=true',
            'stopwaitsecs=3600',
            'redirect_stderr=true',
            "stdout_logfile=/home/upentra/.upentra/workers/{$worker->id}.log",
            'stdout_logfile_maxbytes=10MB',
            'stdout_logfile_backups=3',
        ])."\n";
    }
}
