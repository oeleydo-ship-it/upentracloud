<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Events\DeploymentStatusChanged;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Queues a deployment of the app's branch. A newer deploy supersedes older ones that
 * haven't started (they become cancelled); RunDeployment's per-app lock keeps a
 * running deploy and the next one from overlapping.
 */
final class QueueDeployment
{
    /**
     * @param  'manual'|'push'|'rollback'|'redeploy'|'api'  $trigger
     */
    public function handle(
        Application $app,
        string $trigger,
        ?User $by = null,
        ?string $sha = null,
        ?string $message = null,
        ?Deployment $rollbackOf = null,
        ?BoostSize $boost = null,
        ?array $templateRelease = null,
    ): Deployment {
        [$deployment, $cancelled] = DB::transaction(function () use ($app, $trigger, $by, $sha, $message, $rollbackOf, $boost, $templateRelease): array {
            Application::withoutTeamScope()->whereKey($app->id)->lockForUpdate()->first();
            app(PlanLimitGuard::class)->ensure(Team::query()->findOrFail($app->team_id), 'deploys');

            $cancelled = [];

            foreach (Deployment::withoutTeamScope()->where('application_id', $app->id)->where('status', DeploymentStatus::Queued)->get() as $older) {
                try {
                    $older->transitionTo(DeploymentStatus::Cancelled);
                    $older->forceFill(['failure_reason' => 'A newer deploy replaced this one.'])->save();
                    $cancelled[] = $older;
                } catch (StaleDeploymentState) {
                    // It started in the meantime; the lock will make the new one wait for it.
                }
            }

            $deployment = new Deployment([
                'team_id' => $app->team_id,
                'application_id' => $app->id,
                'status' => DeploymentStatus::Queued,
                'trigger' => $trigger,
                'branch' => $app->branch,
                'commit_sha' => $sha,
                'commit_message' => $message !== null ? Str::limit(strtok($message, "\n") ?: '', 490) : null,
                'triggered_by' => $by?->id,
                'rollback_of' => $rollbackOf?->id,
                // A rollback re-activates a built release: nothing to build.
                'build_boost' => $rollbackOf !== null ? null : ($boost ?? $app->build_boost),
            ]);
            if ($templateRelease !== null) {
                $deployment->forceFill(['template_release' => $templateRelease]);
            }
            $deployment->save();

            // A deploy of the branch head (or of the waiting commit itself) takes the commit
            // a manual-deploy push left waiting; a rollback or older redeploy doesn't.
            if ($rollbackOf === null && ($sha === null || $sha === $app->pending_commit_sha)) {
                Application::withoutTeamScope()->whereKey($app->id)
                    ->update(['pending_commit_sha' => null, 'pending_commit_message' => null, 'pending_commit_at' => null]);
                $app->forceFill(['pending_commit_sha' => null, 'pending_commit_message' => null, 'pending_commit_at' => null])->syncOriginalAttributes(['pending_commit_sha', 'pending_commit_message', 'pending_commit_at']);
            }

            foreach (DeploymentStatus::stages() as $stage) {
                $deployment->stages()->create(['stage' => $stage, 'status' => StageStatus::Pending, 'output' => '']);
            }

            return [$deployment, $cancelled];
        });

        foreach ($cancelled as $older) {
            LiveUpdate::send(new DeploymentStatusChanged($app->ulid, $older->ulid, DeploymentStatus::Cancelled->value));
        }

        LiveUpdate::send(new DeploymentStatusChanged($app->ulid, $deployment->ulid, DeploymentStatus::Queued->value));
        RunDeployment::dispatch($deployment->id);

        return $deployment;
    }
}
