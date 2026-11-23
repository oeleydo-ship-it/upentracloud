<?php

declare(strict_types=1);

namespace App\Domains\Applications\Jobs;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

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

    public int $maxExceptions = 1;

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
            $server = Server::withoutTeamScope()->find($this->serverId);

            if ($server === null) {
                return;
            }

            $ssh->runScript($server, $scripts->render('deploy.remove-app', [
                'slug' => $this->slug,
                'appPath' => $this->appPath,
                'certificates' => $this->certificates,
                'project' => $this->project,
            ]), timeout: 300);
        } catch (Throwable $e) {
            report($e); // best-effort, as before: the app is already gone from the panel
        } finally {
            $lock->release();
        }
    }
}
