<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerEvent;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Exceptions\HostKeyMismatch;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Str;
use Throwable;

/**
 * One idempotent step of the provisioning chain (spec §7). Steps load the server
 * with team scoping bypassed (jobs have no current team) and do nothing once the
 * server is being deleted. A failure marks the server failed at this step.
 */
abstract class ProvisioningStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(public readonly int $serverId)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('provisioning');
    }

    abstract protected function run(Server $server): void;

    public static function stepName(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    final public function handle(): void
    {
        $server = $this->server();

        if ($server === null || in_array($server->status, [ServerStatus::Deleting, ServerStatus::Deleted], true)) {
            return;
        }

        try {
            $this->run($server);
        } catch (StaleServerState) {
            // Someone else (a delete, a retry) moved the server on; this step's work is moot.
        } catch (ProvisioningFailed|HostKeyMismatch $e) {
            // Final: retrying can't help, so fail now instead of burning the remaining tries.
            $this->fail($e);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $server = $this->server();

        if ($server === null || in_array($server->status, [ServerStatus::Deleting, ServerStatus::Deleted, ServerStatus::Failed], true)) {
            return;
        }

        // Covers TimeoutExceededException too (it extends MaxAttemptsExceededException).
        $interrupted = $exception instanceof MaxAttemptsExceededException;

        // If the worker died mid-script, its finally block never ran; clear the lock so a retry doesn't time out.
        PhpseclibSshService::releaseScriptLock($server->id);

        // A task the interrupted job was running would otherwise stay "running" forever.
        ServerTask::query()
            ->where('server_id', $server->id)
            ->where('status', ServerTaskStatus::Running)
            ->get()
            ->each(fn (ServerTask $task) => $task->forceFill([
                'status' => ServerTaskStatus::Failed,
                'finished_at' => now(),
                'output' => $task->output."\n[The setup job was interrupted.]\n",
            ])->save());

        $server->forceFill([
            'failed_step' => static::stepName(),
            'failure_reason' => $interrupted
                ? 'The setup job was interrupted before it finished. Retry to continue from this step.'
                : self::reasonFor($exception),
        ])->save();

        if ($server->status->canTransitionTo(ServerStatus::Failed)) {
            $server->transitionTo(ServerStatus::Failed, $server->failure_reason);
        }
    }

    protected function server(): ?Server
    {
        return Server::withoutTeamScope()->with('sshKey', 'providerAccount')->find($this->serverId);
    }

    /** When the server entered its current status (for step time limits). */
    protected function enteredCurrentStatusAt(Server $server): CarbonInterface
    {
        $event = ServerEvent::query()
            ->where('server_id', $server->id)
            ->where('to_status', $server->status->value)
            ->latest('id')
            ->first();

        return $event !== null ? $event->created_at : ($server->created_at ?? now());
    }

    /**
     * Customer-facing failure reason. Our own exceptions carry safe messages;
     * anything else is reported and replaced by a generic sentence.
     */
    private static function reasonFor(?Throwable $exception): string
    {
        if ($exception instanceof ProvisioningFailed || $exception instanceof ProviderException || $exception instanceof SshException) {
            return $exception->getMessage();
        }

        if ($exception !== null) {
            report($exception);
        }

        return 'Something went wrong while setting up the server. Retry, or contact support if it keeps failing.';
    }
}
