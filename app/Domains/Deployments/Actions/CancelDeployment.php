<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Events\DeploymentStatusChanged;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Events\LiveUpdate;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * A queued deployment is cancelled at once. One that is cloning, installing or building
 * gets a cancel request: RunDeployment stops before its next stage, before traffic moves to
 * the new release. From the deploying stage on it is too late.
 */
final class CancelDeployment
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return bool true when cancelled now, false when the running job will stop shortly */
    public function handle(Deployment $deployment, User $by): bool
    {
        $deployment->refresh();

        if ($deployment->status === DeploymentStatus::Queued) {
            try {
                $deployment->forceFill(['cancelled_by' => $by->id, 'cancel_requested_at' => Date::now()])->save();
                $deployment->transitionTo(DeploymentStatus::Cancelled);
                LiveUpdate::send(new DeploymentStatusChanged($deployment->application->ulid, $deployment->ulid, DeploymentStatus::Cancelled->value));
                $this->audit->record('deployment.cancelled', $deployment->application, ['deployment' => $deployment->ulid]);

                return true;
            } catch (StaleDeploymentState) {
                $deployment->refresh(); // it started meanwhile; fall through to a cancel request
            }
        }

        if (! $deployment->status->isCancellable()) {
            throw ValidationException::withMessages(['deployment' => $deployment->status->isFinished()
                ? 'This deployment already finished.'
                : 'Too late to cancel: traffic is switching to the new release. Roll back afterwards if needed.']);
        }

        $deployment->forceFill(['cancel_requested_at' => Date::now(), 'cancelled_by' => $by->id])->save();
        $this->audit->record('deployment.cancel_requested', $deployment->application, ['deployment' => $deployment->ulid]);

        return false;
    }
}
