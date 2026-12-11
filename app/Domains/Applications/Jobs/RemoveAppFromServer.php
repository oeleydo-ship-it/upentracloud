<?php

declare(strict_types=1);

namespace App\Domains\Applications\Jobs;

use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Actions\DeleteDatabase;
use App\Domains\Databases\Actions\DeleteDatabaseUser;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Scheduling\Actions\SyncCrontab;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Removes a deleted app's processes, nginx site, certificates and files from its server.
 * It takes the app's deploy lock first, so a deploy still running (which stops at its
 * next stage once it sees the app is gone) can't re-create anything afterwards.
 */
final class RemoveAppFromServer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const RETRY_SECONDS = 15;

    public int $timeout = 360;

    public int $maxExceptions = 8;

    public int $backoff = 30;

    /**
     * @param  list<string>  $certificates
     */
    public function __construct(
        public readonly int $appId,
        public readonly int $serverId,
        public readonly string $slug,
        public readonly string $appPath,
        public readonly array $certificates,
        public readonly ?string $project,
    ) {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('deployments');
    }

    public function retryUntil(): \DateTimeInterface
    {
        // A running deploy holds the lock for at most its own timeout.
        return now()->addSeconds(3600 + 300);
    }

    public function handle(SshService $ssh, ScriptRenderer $scripts): void
    {
        $lock = Cache::lock("deploy:app:{$this->appId}", $this->timeout + 60);

        if (! $lock->get()) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        try {
            $app = Application::withoutTeamScope()->onlyTrashed()->where('server_id', $this->serverId)->find($this->appId);
            if ($app === null) {
                return;
            }
            if ($app->slug !== $this->slug || $app->path() !== $this->appPath) {
                throw new RuntimeException('Site identity changed during cleanup.');
            }
            $server = Server::withoutTeamScope()->find($this->serverId);

            if ($server === null) {
                return;
            }

            DB::transaction(function () use ($server): void {
                $crons = CronJob::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $this->appId);
                if ($crons->delete() && ! app(SyncCrontab::class)->handle($server)) {
                    throw new RuntimeException('Could not remove site cron jobs.');
                }
                $workers = Worker::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $this->appId);
                if ($workers->delete() && ! app(SyncWorkers::class)->handle($server)) {
                    throw new RuntimeException('Could not remove site workers.');
                }
            });

            $result = $ssh->runScript($server, $scripts->render('deploy.remove-app', [
                'slug' => $this->slug,
                'appPath' => $this->appPath,
                'certificates' => $this->certificates,
                'project' => $this->project,
            ]), timeout: 300);
            if (! $result->successful()) {
                throw new RuntimeException("Server cleanup failed for site {$this->appId} (exit {$result->exitCode}).");
            }
            foreach (DatabaseInstance::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $app->id)->get() as $database) {
                app(DeleteDatabase::class)->handle($database, $database->name);
            }
            foreach (DatabaseUser::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $app->id)->get() as $user) {
                if ($user->databases()->exists()) {
                    $user->forceFill(['application_id' => null])->save();
                } else {
                    app(DeleteDatabaseUser::class)->handle($user, $user->username);
                }
            }
            $app->forceDelete();
        } finally {
            $lock->release();
        }
    }
}
