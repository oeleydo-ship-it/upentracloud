<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Actions\RemoveDomain;
use App\Domains\Domains\Models\Domain;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Models\User;

/**
 * Deletes an app: stops queued deploys, removes its domains (and the free address's DNS
 * record), its GitHub deploy key and webhook, then its processes, nginx site and files
 * on the server. Clean-up outside the database is best-effort. Authorization:
 * ApplicationPolicy::delete.
 */
final class DeleteApplication
{
    public function __construct(
        private readonly RemoveDomain $removeDomain,
        private readonly GitHubAccounts $github,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Application $app, User $by): void
    {
        foreach (Deployment::withoutTeamScope()->where('application_id', $app->id)->where('status', DeploymentStatus::Queued)->get() as $queued) {
            try {
                $queued->transitionTo(DeploymentStatus::Cancelled);
            } catch (StaleDeploymentState) {
                // already started; the deploy notices the app is gone
            }
        }

        $certificates = Domain::withoutTeamScope()->where('application_id', $app->id)->where('certificate_status', '!=', 'none')->pluck('hostname')->all();
        $app->delete();
        $this->audit->record('app.deleted', $app, ['name' => $app->name]);

        foreach (Domain::withoutTeamScope()->where('application_id', $app->id)->get() as $domain) {
            $this->removeDomain->handle($domain, appDeleted: true);
        }

        $this->removeGitHubHooks($app, $by);

        // Queued behind any running deploy of this app (it holds the app's deploy lock).
        RemoveAppFromServer::dispatch(
            $app->id, $app->server_id, $app->slug, $app->path(), array_values($certificates),
            $app->isTemplate() ? $app->composeProject() : null,
        );
    }

    private function removeGitHubHooks(Application $app, User $by): void
    {
        $account = $this->github->for($by);

        if ($app->repository_full_name === null || $account === null) {
            return;
        }

        // An unreadable token (APP_KEY changed) must not block deleting the app.
        $client = rescue(fn () => $this->github->client($account), report: false);

        if ($client === null) {
            return;
        }

        foreach ([[$app->github_deploy_key_id, 'removeDeployKey'], [$app->github_hook_id, 'deleteWebhook']] as [$id, $method]) {
            if ($id !== null) {
                rescue(fn () => $client->{$method}($app->repository_full_name, (int) $id), report: false);
            }
        }
    }
}
