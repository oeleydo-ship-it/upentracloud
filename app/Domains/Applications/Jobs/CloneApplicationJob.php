<?php

declare(strict_types=1);

namespace App\Domains\Applications\Jobs;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Events\DeploymentStatusChanged;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Notifications\SiteCloneFinished;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * Performs a zero-downtime clone of a live site (files + shared storage + .env)
 * to the same server or another server, activates Nginx/FPM, and notifies the user.
 */
final class CloneApplicationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(
        public readonly int $sourceAppId,
        public readonly int $targetAppId,
        public readonly int $deploymentId,
        public readonly int $initiatedByUserId,
    ) {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('deployments');
    }

    public function handle(
        SshService $ssh,
        ScriptRenderer $scripts,
        EnvRenderer $env,
        SiteConfig $siteConfig,
        LaravelAppSetup $laravelSetup,
        Notifier $notifier,
    ): void {
        $source = Application::withoutTeamScope()->with('server')->find($this->sourceAppId);
        $target = Application::withoutTeamScope()->with(['server', 'domains', 'templateInstall'])->find($this->targetAppId);
        $deployment = Deployment::withoutTeamScope()->find($this->deploymentId);

        if ($source === null || $target === null || $deployment === null) {
            return;
        }

        $deployment->forceFill(['status' => DeploymentStatus::Deploying, 'started_at' => now()])->save();
        LiveUpdate::send(new DeploymentStatusChanged($target->ulid, $deployment->ulid, DeploymentStatus::Deploying->value));

        $targetServer = $target->server;
        $sourceServer = $source->server;
        $releasePath = $target->path().'/releases/'.$deployment->ulid;
        $effectiveType = $target->effectiveType() ?? $target->type;
        $isLaravel = $effectiveType === AppType::Laravel;

        try {
            // 1. Upload .env files and deploy key with 0600 permissions to target server.
            $uploads = '/root/.upentra/uploads/'.$deployment->ulid;
            $ssh->execute($targetServer, 'install -d -m 700 /root/.upentra/uploads');

            $files = array_combine(array_values(EnvRenderer::FORMATS), array_values($env->formats($target)));
            $envUploads = [];
            foreach ($files as $name => $contents) {
                $ssh->upload($targetServer, $contents, $uploads.$name);
                $envUploads[$name] = $uploads.$name;
            }
            $ssh->upload($targetServer, $target->deploy_key_private, "{$uploads}.key");

            $prepareRes = $ssh->runScript($targetServer, $scripts->render('deploy.prepare', [
                'appPath' => $target->path(),
                'envUploads' => $envUploads,
                'keyUpload' => "{$uploads}.key",
            ]), timeout: 120);

            if (! $prepareRes->successful()) {
                throw new RuntimeException('Failed to prepare target app directory and .env.');
            }

            // 2. Copy all files (release + shared storage) with zero downtime on source.
            $phpData = [
                'isLaravel' => $isLaravel,
                'phpBin' => PhpVersionManager::binaryFor($target->phpVersion()),
                'fpmService' => PhpVersionManager::fpmServiceFor($target->phpVersion()),
            ];

            if ($sourceServer->id === $targetServer->id) {
                $copyRes = $ssh->runScript($targetServer, $scripts->renderAsUser('deploy.clone-local', [
                    'sourcePath' => $source->path(),
                    'targetPath' => $target->path(),
                    'release' => $releasePath,
                    ...$phpData,
                ]), timeout: 600);

                if (! $copyRes->successful()) {
                    throw new RuntimeException('Failed to copy site files on the server.');
                }
            } else {
                $srcArchive = "/root/.upentra/uploads/clone-{$deployment->ulid}.tar.gz";
                $dstArchive = "/tmp/upentra-clone-{$deployment->ulid}.tar.gz";

                $exportRes = $ssh->runScript($sourceServer, $scripts->render('deploy.clone-export', [
                    'sourcePath' => $source->path(),
                    'archivePath' => $srcArchive,
                ]), timeout: 600);

                if (! $exportRes->successful()) {
                    throw new RuntimeException('Failed to archive source site files for transfer.');
                }

                try {
                    $archiveBytes = $ssh->download($sourceServer, $srcArchive);
                } finally {
                    $ssh->execute($sourceServer, 'rm -f '.escapeshellarg($srcArchive), timeout: 30);
                }

                $ssh->upload($targetServer, $archiveBytes, $dstArchive);
                $ssh->execute($targetServer, 'chown upentra:upentra '.escapeshellarg($dstArchive).' && chmod 600 '.escapeshellarg($dstArchive), timeout: 30);

                $importRes = $ssh->runScript($targetServer, $scripts->renderAsUser('deploy.clone-import', [
                    'targetPath' => $target->path(),
                    'release' => $releasePath,
                    'archivePath' => $dstArchive,
                    ...$phpData,
                ]), timeout: 600);

                if (! $importRes->successful()) {
                    throw new RuntimeException('Failed to extract and activate cloned files on target server.');
                }
            }

            if ($isLaravel && AppDatabaseProvisioner::usesPostgres($target)) {
                app(PhpVersionManager::class)->ensurePgsql($targetServer, $target->phpVersion());
            }

            // 3. Configure and reload Nginx on target server without downtime.
            $port = $effectiveType->isProxied() ? $target->port_blue : null;
            $installSiteRes = $ssh->runScript($targetServer, $scripts->render(
                'deploy.install-site',
                $siteConfig->installData($target, $effectiveType, null, $port),
            ), timeout: 120);

            if (! $installSiteRes->successful()) {
                throw new RuntimeException('Nginx rejected the cloned site configuration.');
            }

            if ($isLaravel) {
                $laravelSetup->syncEnabledServices($target, User::query()->find($this->initiatedByUserId));
            }

            $deployment->forceFill([
                'release_path' => $releasePath,
                'status' => DeploymentStatus::Completed,
                'finished_at' => now(),
            ])->save();

            LiveUpdate::send(new DeploymentStatusChanged($target->ulid, $deployment->ulid, DeploymentStatus::Completed->value));

            foreach ($target->domains()->whereNotNull('verified_at')->where('certificate_status', 'none')->pluck('id') as $domainId) {
                IssueCertificate::dispatch((int) $domainId);
            }

            $this->notifyFinished($source, $target, $deployment, true, null, $notifier);
        } catch (Throwable $e) {
            report($e);
            $reason = SecretRedactor::for($target)->redact($e->getMessage());
            $deployment->forceFill([
                'status' => DeploymentStatus::Failed,
                'failure_reason' => $reason,
                'finished_at' => now(),
            ])->save();

            LiveUpdate::send(new DeploymentStatusChanged($target->ulid, $deployment->ulid, DeploymentStatus::Failed->value));
            $this->notifyFinished($source, $target, $deployment, false, $reason, $notifier);
        }
    }

    private function notifyFinished(
        Application $source,
        Application $target,
        Deployment $deployment,
        bool $succeeded,
        ?string $failureReason,
        Notifier $notifier,
    ): void {
        $team = Team::query()->find($target->team_id);
        if ($team !== null) {
            $notifier->send(
                $team,
                $succeeded ? NotificationEvent::DeploymentCompleted : NotificationEvent::DeploymentFailed,
                $deployment,
            );
        }

        $user = User::query()->find($this->initiatedByUserId);
        if ($user !== null) {
            $user->notify(new SiteCloneFinished($source->name, $target, $succeeded, $failureReason));
        }
    }
}
