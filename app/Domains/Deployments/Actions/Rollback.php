<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Services\ReleaseHistory;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Puts an earlier successful release back in front of traffic: a new deployment that
 * re-activates that release (no clone, install or build) and health-checks it.
 * Authorization: ApplicationPolicy::deploy.
 */
final class Rollback
{
    public function __construct(
        private readonly QueueDeployment $queue,
        private readonly ReleaseHistory $releases,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(Application $app, Deployment $target, User $by): Deployment
    {
        $error = match (true) {
            $app->isTemplate() => "Marketplace apps can't be rolled back, because their data has moved on. Redeploy instead.",
            $target->status !== DeploymentStatus::Completed || $target->release_path === null => 'Only a successful deploy can be rolled back to.',
            $this->releases->live($app)?->release_path === $target->release_path => 'That release is already live.',
            ! in_array($target->release_path, $this->releases->kept($app), true) => 'That release is no longer on the server. Redeploy that commit instead.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['deployment' => $error]);
        }

        $deployment = $this->queue->handle($app, 'rollback', $by, $target->commit_sha, $target->commit_message, rollbackOf: $target);
        $this->audit->record('app.rolled_back', $app, ['to' => $target->ulid, 'commit' => $target->commit_sha]);

        return $deployment;
    }
}
