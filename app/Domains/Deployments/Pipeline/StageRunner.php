<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Events\DeploymentOutput;
use App\Domains\Deployments\Events\DeploymentStageChanged;
use App\Domains\Deployments\Exceptions\DeploymentCancelled;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Services\SshTroubleshooter;
use App\Domains\Shared\Support\LiveOutputBuffer;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use Throwable;

/**
 * Runs one stage: moves the deployment to it, keeps its stage row's status and output
 * current, and broadcasts both on `private-apps.{ulid}`.
 */
final class StageRunner
{
    /**
     * @throws DeploymentFailed
     * @throws StaleDeploymentState when the deployment was finished elsewhere
     * @throws DeploymentCancelled when a cancel was requested before this stage
     */
    public function run(DeploymentContext $context, PipelineStage $stage): void
    {
        // A cancel request stops the deploy between stages, but only while traffic still goes
        // to the old release (cloning..building); after that it runs to the end.
        if ($context->deployment->status->isCancellable()
            && Deployment::withoutTeamScope()->whereKey($context->deployment->id)->whereNotNull('cancel_requested_at')->exists()) {
            throw new DeploymentCancelled;
        }

        // Deleting an app doesn't wait for its deploy; the deploy stops here instead.
        if (Application::withTrashed()->withoutGlobalScopes()->whereKey($context->app->id)->whereNotNull('deleted_at')->exists()) {
            throw new DeploymentFailed('The app was deleted.');
        }

        $row = DeploymentStage::query()->firstOrCreate(
            ['deployment_id' => $context->deployment->id, 'stage' => $stage->name()],
            ['status' => StageStatus::Pending, 'output' => ''],
        );

        $rollbackSkips = $context->isRollback() && in_array($stage->name(), [DeploymentStatus::Installing, DeploymentStatus::Building], true);

        if ($rollbackSkips || ! $stage->appliesTo($context->type)) {
            $this->mark($context, $row, StageStatus::Skipped);

            return;
        }

        $context->deployment->transitionTo($stage->name());
        $row->forceFill(['started_at' => now()])->save();
        $this->mark($context, $row, StageStatus::Running);

        $output = new LiveOutputBuffer(
            stored: fn (): string => $row->output,
            persist: fn (string $text) => $row->forceFill(['output' => $text])->save(),
            broadcast: fn (string $piece) => LiveUpdate::send(new DeploymentOutput($context->app->ulid, $context->deployment->ulid, $stage->name()->value, $piece)),
        );
        $context->useOutput($output);

        try {
            $stage->run($context);
        } catch (SshException $e) {
            $this->fail($context, $row, $output);

            $why = $e instanceof SshUnreachable ? app(SshTroubleshooter::class)->explain($context->server, $e) : $e->getMessage();

            throw new DeploymentFailed("Lost the connection to the server: {$why}", previous: $e);
        } catch (Throwable $e) {
            $this->fail($context, $row, $output);

            throw $e;
        }

        $context->flushOutput();
        $output->close();
        $context->useOutput(null);
        $row->forceFill(['finished_at' => now()])->save();
        $this->mark($context, $row, StageStatus::Done);
    }

    private function fail(DeploymentContext $context, DeploymentStage $row, LiveOutputBuffer $output): void
    {
        $context->flushOutput();
        $output->close();
        $context->useOutput(null);
        $row->forceFill(['finished_at' => now()])->save();
        $this->mark($context, $row, StageStatus::Failed);
    }

    private function mark(DeploymentContext $context, DeploymentStage $row, StageStatus $status): void
    {
        $row->forceFill(['status' => $status])->save();

        LiveUpdate::send(new DeploymentStageChanged($context->app->ulid, $context->deployment->ulid, $row->stage->value, $status->value));
    }
}
