<?php

declare(strict_types=1);

namespace App\Domains\Applications\Jobs;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Actions\DeleteDatabase;
use App\Domains\Databases\Actions\DeleteDatabaseUser;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Scheduling\Actions\SyncCrontab;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Removes a deleted app's processes, nginx site, certificates, files and the databases
 * Upentra provisioned for it from its server. Until that succeeds the app stays
 * soft-deleted, with the last failure kept on it (and in the audit log); `apps:remove-leftovers`
 * runs it again.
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
                // The server (and everything on it) is gone: nothing is left to remove.
                $app->forceDelete();

                return;
            }

            // Every part is tried even when another fails, so one stuck step never leaves
            // the app's folder or databases behind; the failures are kept and retried.
            $errors = [];
            $attempt = static function (callable $step) use (&$errors): void {
                try {
                    $step();
                } catch (Throwable $e) {
                    $errors[] = $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
                }
            };

            $attempt(fn () => DB::transaction(function () use ($server): void {
                $crons = CronJob::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $this->appId);
                if ($crons->delete() && ! app(SyncCrontab::class)->handle($server)) {
                    throw new RuntimeException('Could not remove the app\'s cron jobs.');
                }
                $workers = Worker::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $this->appId);
                if ($workers->delete() && ! app(SyncWorkers::class)->handle($server)) {
                    throw new RuntimeException('Could not remove the app\'s workers.');
                }
            }));

            $attempt(function () use ($ssh, $scripts, $server): void {
                $result = $ssh->runScript($server, $scripts->render('deploy.remove-app', [
                    'slug' => $this->slug,
                    'appPath' => $this->appPath,
                    'certificates' => $this->certificates,
                    'project' => $this->project,
                ]), timeout: 300);
                if (! $result->successful()) {
                    throw new RuntimeException(self::scriptFailure($result->output, $result->exitCode, $result->timedOut));
                }
            });

            // Only the database and user Upentra created for this app (application_id is set
            // by AppDatabaseProvisioner alone); databases the user made or linked are kept.
            foreach (DatabaseInstance::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $app->id)->get() as $database) {
                $attempt(fn () => app(DeleteDatabase::class)->handle($database, $database->name));
            }
            foreach (DatabaseUser::withoutTeamScope()->where('server_id', $server->id)->where('application_id', $app->id)->get() as $user) {
                $attempt(function () use ($user, $app): void {
                    $grants = $user->databases()->withoutGlobalScopes();
                    if ((clone $grants)->where(fn ($q) => $q->whereNull('database_instances.application_id')->orWhere('database_instances.application_id', '!=', $app->id))->exists()) {
                        // Also granted on a database the user keeps: the login stays theirs.
                        $user->forceFill(['application_id' => null])->save();
                    } elseif (! $grants->exists()) {
                        app(DeleteDatabaseUser::class)->handle($user, $user->username);
                    }
                    // else: the app's own database couldn't be dropped; the user goes on a retry.
                });
            }

            if ($errors !== []) {
                $this->recordFailure($app, implode(' ', array_unique($errors)));

                throw new RuntimeException("Server cleanup failed for site {$this->appId}: ".implode(' ', array_unique($errors)));
            }

            app(AuditLogger::class)->record('app.removed_from_server', $app, ['name' => $app->name, 'path' => $this->appPath], Team::query()->find($app->team_id));
            $app->forceDelete();
        } finally {
            $lock->release();
        }
    }

    /** The script's own summary of what it couldn't remove, else its exit status. */
    public static function scriptFailure(string $output, int $exitCode, bool $timedOut): string
    {
        if ($timedOut) {
            return 'Removing the app from the server timed out.';
        }
        if (preg_match('/^Clean-up incomplete: (.+)$/m', $output, $m) === 1) {
            return 'Could not remove from the server: '.trim($m[1]).'.';
        }

        return "Removing the app from the server failed (exit {$exitCode}).";
    }

    private function recordFailure(Application $app, string $error): void
    {
        $first = $app->removal_failed_at === null;
        $app->forceFill(['removal_error' => Str::limit($error, 2000), 'removal_failed_at' => now()])->save();

        if ($first) {
            app(AuditLogger::class)->record('app.removal_failed', $app, ['name' => $app->name, 'error' => Str::limit($error, 500)], Team::query()->find($app->team_id));
        }
    }
}
