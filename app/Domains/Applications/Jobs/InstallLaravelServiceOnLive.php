<?php

declare(strict_types=1);

namespace App\Domains\Applications\Jobs;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Installs a Laravel service (Horizon, Queue, Reverb) or Composer plugin on a live release.
 * `composer require` and `optimize` take minutes, longer than Cloudflare (100 s) waits on a
 * web request, so this runs on the queue. The panel reads the outcome from
 * LaravelAppSetup::pending() and ::lastError() through the status endpoint.
 */
final class InstallLaravelServiceOnLive implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const RETRY_SECONDS = 15;

    public int $timeout = 900;

    public int $maxExceptions = 1;

    /**
     * @param  'service'|'plugin'  $kind
     */
    public function __construct(
        public readonly int $appId,
        public readonly string $kind,
        public readonly string $target,
        public readonly ?int $userId,
    ) {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('deployments');
    }

    public function retryUntil(): \DateTimeInterface
    {
        // Waits out a deploy that holds the app's lock.
        return now()->addSeconds(3600 + 300);
    }

    public function handle(LaravelAppSetup $setup): void
    {
        $lock = Cache::lock("deploy:app:{$this->appId}", $this->timeout + 60);

        if (! $lock->get()) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        try {
            $app = Application::withoutTeamScope()->find($this->appId);
            if ($app === null) {
                return;
            }
            $by = $this->userId === null ? null : User::query()->find($this->userId);

            try {
                if ($this->kind === 'plugin') {
                    $setup->installPluginOnLive($app, $this->target, $by);
                } else {
                    $setup->installServiceOnLive($app, $this->target, $by);
                }
                LaravelAppSetup::clearError($app, $this->target);
            } catch (ValidationException $e) {
                LaravelAppSetup::recordError($app, $this->target, (string) collect($e->errors())->flatten()->first());
            }

            LaravelAppSetup::finishPending($app, $this->target);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $e): void
    {
        $app = Application::withoutTeamScope()->find($this->appId);
        if ($app === null) {
            return;
        }

        LaravelAppSetup::recordError($app, $this->target, 'The install stopped before it finished. Check the Server Logs, then Repair.');
        LaravelAppSetup::finishPending($app, $this->target);
    }
}
