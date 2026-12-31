<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Jobs;

use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\BuildBoost\Services\BoostedBuild;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Events\DeploymentStatusChanged;
use App\Domains\Deployments\Exceptions\DeploymentCancelled;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineFactory;
use App\Domains\Deployments\Pipeline\StageRunner;
use App\Domains\Deployments\Services\ReleaseHistory;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Monitoring\Services\ServerHealthAlerts;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Services\MemoryProbe;
use App\Domains\Servers\Services\SshTroubleshooter;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs one deployment. Deploys of the same app take a cache lock so they never
 * overlap; one cancelled while it waited exits without touching the server. The
 * production .env and deploy key go up over SFTP and are installed 0600, never echoed.
 */
final class RunDeployment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** While another deploy of the app runs, the job goes back on the queue this often. */
    public const RETRY_SECONDS = 15;

    public const TIMEOUT_SECONDS = 3600;

    public int $timeout = self::TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    /** Releases while waiting for the lock are free; any real exception fails the job. */
    public int $maxExceptions = 1;

    /** When the job was queued, to give up waiting for the lock after `deployments.lock_wait`. */
    public readonly int $queuedAt;

    public function __construct(public readonly int $deploymentId)
    {
        $this->queuedAt = now()->getTimestamp();
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('deployments');
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addSeconds((int) config('deployments.lock_wait') + 2 * self::RETRY_SECONDS);
    }

    public function handle(StageRunner $runner, PipelineFactory $pipeline, SshService $ssh, EnvRenderer $env): void
    {
        $deployment = $this->deployment();

        if ($deployment === null || $deployment->status !== DeploymentStatus::Queued) {
            return;
        }

        // Never wait inside the job: that would hold a shared deploy worker and eat into the timeout.
        $lock = Cache::lock("deploy:app:{$deployment->application_id}", $this->timeout + 60);

        if (! $lock->get()) {
            if (now()->getTimestamp() - $this->queuedAt >= (int) config('deployments.lock_wait')) {
                $this->fail_($deployment, 'Another deploy of this app is still running. Deploy again when it finishes.');
            } else {
                $this->release(self::RETRY_SECONDS);
            }

            return;
        }

        try {
            $this->deploy($runner, $pipeline, $ssh, $env);
        } finally {
            $lock->release();
        }
    }

    private function deploy(StageRunner $runner, PipelineFactory $pipeline, SshService $ssh, EnvRenderer $env): void
    {
        $deployment = $this->deployment();

        if ($deployment === null || $deployment->status !== DeploymentStatus::Queued) {
            return; // superseded or cancelled while waiting for the lock
        }

        $app = $deployment->application;

        if ($app->trashed()) {
            $this->fail_($deployment, 'The app was deleted.');

            return;
        }

        if ($app->server->status !== ServerStatus::Ready) {
            $this->fail_($deployment, "The server isn't ready, so nothing was deployed. Check the server, then deploy again.");

            return;
        }

        $context = DeploymentContext::for($deployment);
        $context->useRedactor(SecretRedactor::for($app));

        try {
            $this->checkMemory($context);
            $this->prepare($context, $ssh, $env);

            try {
                foreach ($pipeline->stages() as $stage) {
                    // Cloning can add env values (an auto-provisioned database), so re-read them per stage.
                    $context->useRedactor(SecretRedactor::for($app));
                    $runner->run($context, $stage);
                }
            } catch (Throwable $e) {
                app(BoostedBuild::class)->finish($context, $e);

                throw $e;
            }
            app(BoostedBuild::class)->finish($context, null);

            $deployment->forceFill(['release_path' => $context->releasePath, 'color' => $context->color])->save();
            $deployment->transitionTo(DeploymentStatus::Completed);
            $app->forceFill(['active_color' => $context->color ?? $app->active_color])->save();
        } catch (DeploymentFailed $e) {
            $this->fail_($deployment, $e->getMessage());

            if (str_contains($e->getMessage(), DeploymentContext::OUT_OF_MEMORY)) {
                $this->memoryAfterFailure($context);
            }

            return;
        } catch (SshException $e) {
            // The server is not marked offline for this: ProbeServer decides that after several checks.
            $this->fail_($deployment, 'Lost the connection to the server: '.app(SshTroubleshooter::class)->explain($context->server, $e));
            ProbeServer::dispatch($context->server->id);

            return;
        } catch (StaleDeploymentState) {
            return; // finished elsewhere (interrupted and marked failed)
        } catch (DeploymentCancelled) {
            $this->cancel($deployment, $context);

            return;
        } catch (Throwable $e) {
            report($e);
            $deployment->stages()->where('status', StageStatus::Running)->update(['status' => StageStatus::Failed, 'finished_at' => now()]);
            $this->fail_($deployment, "Something went wrong on Upentra's side. Deploy again, and contact support if it keeps happening.");

            return;
        }

        LiveUpdate::send(new DeploymentStatusChanged($app->ulid, $deployment->ulid, DeploymentStatus::Completed->value));
        self::notify($deployment, NotificationEvent::DeploymentCompleted);
        $this->cleanup($context);

        // The site is live now, so verified domains without a certificate can get one.
        foreach ($app->domains()->whereNotNull('verified_at')->where('certificate_status', 'none')->pluck('id') as $domainId) {
            IssueCertificate::dispatch((int) $domainId);
        }
    }

    /**
     * Read the server's free memory (RAM + swap) before installing anything. Short of room for
     * a pull or build, a swap file is added when there is none (as provisioning does for small
     * boxes); still short, the team is warned. Almost out, the deploy doesn't start at all, so
     * an install never pushes the box into the OOM killer. Unreadable output never blocks.
     *
     * @throws DeploymentFailed when the server is almost out of memory
     * @throws SshException
     */
    private function checkMemory(DeploymentContext $context): void
    {
        $probe = app(MemoryProbe::class);
        $alerts = app(ServerHealthAlerts::class);
        $server = $context->server;
        $memory = $probe->read($server);

        if ($memory === null) {
            return;
        }

        // Small servers get swap up to their RAM, once a day: builds that briefly need more than
        // RAM then slow down instead of being killed for memory.
        if (! $context->isRollback()
            && $memory['total'] < MemoryProbe::GROW_SWAP_BELOW_MB
            && $memory['swapTotal'] < $memory['total']
            && Cache::add("swap-grown:{$server->id}", true, now()->addDay())
            && $probe->growSwap($server, $memory['total'], $memory['swapTotal'])) {
            $memory = $probe->read($server) ?? $memory;
        }

        if ($memory['free'] < MemoryProbe::BUILD_HEADROOM_MB && $memory['swapTotal'] === 0 && ! $context->isRollback() && $probe->addSwap($server)) {
            $memory = $probe->read($server) ?? $memory;
        }

        if ($memory['free'] >= MemoryProbe::BUILD_HEADROOM_MB) {
            $alerts->memoryRecovered($server);

            return;
        }

        $app = $context->app->name;

        if ($memory['free'] < MemoryProbe::CRITICAL_MB) {
            $alerts->lowMemory($server, $memory, "{$app} wasn't installed because {$server->name} is almost out of memory.");

            throw new DeploymentFailed(sprintf(
                "%s has only %s of memory free (RAM and swap), so nothing was installed and the server wasn't overloaded. Stop apps you don't need or resize the server, then deploy again.",
                $server->name,
                MemoryProbe::mb($memory['free']),
            ));
        }

        $alerts->lowMemory($server, $memory, "{$app} is installing on {$server->name} with little free memory, so it may be slow or fail.");
    }

    /** After a step was killed for memory, tell the team how short the server is. Best-effort. */
    private function memoryAfterFailure(DeploymentContext $context): void
    {
        try {
            $memory = app(MemoryProbe::class)->read($context->server);

            if ($memory !== null) {
                app(ServerHealthAlerts::class)->lowMemory($context->server, $memory, "Installing {$context->app->name} ran out of memory.");
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Upload the env files and deploy key as root-only files, then install them for upentra.
     * Git apps get one env file per runtime format (see EnvRenderer); marketplace apps one.
     */
    private function prepare(DeploymentContext $context, SshService $ssh, EnvRenderer $env): void
    {
        $uploads = '/root/.upentra/uploads/'.$context->deployment->ulid;
        $ssh->execute($context->server, 'install -d -m 700 /root/.upentra/uploads');

        $files = $context->app->isTemplate()
            ? ['.env' => $this->envFile($context, $env)]
            : array_combine(array_values(EnvRenderer::FORMATS), array_values($env->formats($context->app)));
        $envUploads = [];

        foreach ($files as $name => $contents) {
            $ssh->upload($context->server, $contents, $uploads.$name);
            $envUploads[$name] = $uploads.$name;
        }

        $ssh->upload($context->server, $context->app->deploy_key_private, "{$uploads}.key");

        $context->run('deploy.prepare', [
            'appPath' => $context->app->path(),
            'envUploads' => $envUploads,
            'keyUpload' => "{$uploads}.key",
        ], failure: "Couldn't prepare the app folder on the server.", asRoot: true, timeout: 120);
    }

    /**
     * Git apps get a dotenv file; marketplace apps get compose's literal format with the
     * values Upentra fills in (port, address).
     *
     * @throws DeploymentFailed when a value can't be written for compose
     */
    private function envFile(DeploymentContext $context, EnvRenderer $env): string
    {
        $app = $context->app;

        if (! $app->isTemplate()) {
            return $env->render($app);
        }

        /** @var array<string, string> $values */
        $values = $app->production()->variables()->pluck('value', 'key')->all();

        foreach ($values as $key => $value) {
            if (! ComposeRenderer::writable($value)) {
                throw new DeploymentFailed("{$key} can't contain quotes or line breaks, or end with a backslash. Change it in the Environment tab, then deploy again.");
            }
        }

        $renderer = app(ComposeRenderer::class);

        return $renderer->envFile([...$values, ...$renderer->reserved($app)]);
    }

    /** Remove releases beyond the last few successful ones. A failure here doesn't fail the deploy. */
    private function cleanup(DeploymentContext $context): void
    {
        $keep = array_map(basename(...), app(ReleaseHistory::class)->kept($context->app));

        try {
            $context->run('deploy.cleanup', ['appPath' => $context->app->path(), 'keepReleases' => $keep], failure: 'Cleanup failed.', timeout: 300);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Stopped on request before traffic moved: the live release is untouched; drop the unfinished one. */
    private function cancel(Deployment $deployment, DeploymentContext $context): void
    {
        try {
            $deployment->transitionTo(DeploymentStatus::Cancelled);
        } catch (StaleDeploymentState) {
            return;
        }

        $deployment->stages()->where('status', StageStatus::Pending)->update(['status' => StageStatus::Skipped]);
        LiveUpdate::send(new DeploymentStatusChanged($deployment->application->ulid, $deployment->ulid, DeploymentStatus::Cancelled->value));
        $this->cleanup($context);
    }

    /** The worker died or the job timed out mid-deploy. */
    public function failed(?Throwable $exception): void
    {
        $deployment = $this->deployment();

        if ($deployment === null || $deployment->status->isFinished()) {
            return;
        }

        $deployment->stages()->where('status', StageStatus::Running)->update(['status' => StageStatus::Failed, 'finished_at' => now()]);
        $this->fail_($deployment, 'The deploy was interrupted. Deploy again.');
    }

    private function fail_(Deployment $deployment, string $reason): void
    {
        $redacted = SecretRedactor::for($deployment->application)->redact($reason);

        try {
            $deployment->forceFill(['failure_reason' => $redacted])->save();
            $deployment->transitionTo(DeploymentStatus::Failed);
        } catch (StaleDeploymentState) {
            return;
        }

        LiveUpdate::send(new DeploymentStatusChanged($deployment->application->ulid, $deployment->ulid, DeploymentStatus::Failed->value));
        self::notify($deployment, NotificationEvent::DeploymentFailed);
    }

    /** Best-effort: a mail problem must never change the deployment's outcome. */
    private static function notify(Deployment $deployment, NotificationEvent $event): void
    {
        try {
            $team = Team::query()->find($deployment->application->team_id);

            if ($team !== null) {
                app(Notifier::class)->send($team, $event, $deployment);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function deployment(): ?Deployment
    {
        return Deployment::withoutTeamScope()->with('application')->find($this->deploymentId);
    }
}
