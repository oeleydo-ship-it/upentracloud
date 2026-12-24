<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Support\GitCredentials;
use App\Domains\Marketplace\Actions\InstallTemplate;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class StagingController
{
    public static function details(Application $app, User $user): array
    {
        $related = Application::query()->where('team_id', $app->team_id);
        if ($app->staging_for_id !== null) {
            $live = $related->find($app->staging_for_id);

            return ['role' => 'staging', 'live' => $live && $user->can('view', $live) ? $live->ulid : null];
        }
        $stage = $related->where('staging_for_id', $app->id)->first();
        if ($stage === null) {
            $variables = $app->templateInstall?->template->environment_variables ?? [];

            return ['role' => 'live', 'fields' => collect($variables)->where('generate', 'none')
                ->map(fn ($field) => ['key' => $field['key'], 'label' => $field['label'],
                    'required' => $field['required'] && empty($field['default'])])->values()->all()];
        }
        if (! $user->can('view', $stage)) {
            return ['role' => 'restricted'];
        }
        $release = $stage->deployments()->latest('id')->first();
        $domain = $stage->domains()->where('kind', 'platform')->whereNotNull('verified_at')->first();

        return ['role' => 'live', 'site' => $stage->ulid, 'status' => $release?->status->value,
            'url' => $domain ? (in_array($domain->certificate_status, ['issued', 'cloudflare'], true) ? 'https://' : 'http://').$domain->hostname : null,
            'candidate' => $release?->status === DeploymentStatus::Completed && $user->can('deploy', $stage)
                && ($stage->isTemplate() ? $release->template_release !== null : $release->commit_sha !== null)
                ? $release->ulid : null, 'commit' => $release?->commit_sha];
    }

    public function store(Request $request, Application $app, CreateApplication $create, InstallTemplate $install): RedirectResponse
    {
        Gate::authorize('create', Application::class);
        Gate::authorize('update', $app);
        Gate::authorize('deploy', $app);
        $input = $request->validate(['values' => ['sometimes', 'array'], 'values.*' => ['nullable', 'string', 'max:500']]);
        $team = app(CurrentTeam::class)->get();
        $user = $request->user();

        $stage = DB::transaction(function () use ($app, $create, $install, $input, $team, $user): Application {
            $live = Application::query()->lockForUpdate()->findOrFail($app->id);
            abort_if($live->staging_for_id !== null, 422);
            $existing = Application::query()->withTrashed()->where('staging_for_id', $live->id)->first();
            if ($existing !== null) {
                if ($existing->trashed()) {
                    throw ValidationException::withMessages(['staging' => 'The previous staging site is still being removed.']);
                }
                Gate::authorize('view', $existing);

                return $existing;
            }
            $options = ['name' => substr($live->slug, 0, 40).'-staging', 'server' => $live->server->ulid];
            if ($live->isTemplate()) {
                $template = $live->templateInstall?->template ?? abort(422, 'Missing installed template.');
                $stage = $install->handle($team, $user, $template, [...$options, 'values' => $input['values'] ?? []], $live);
            } else {
                $stage = $create->handle($team, $user, [
                    ...$options, 'type' => $live->type->value, 'repository_url' => $live->repository_url,
                    'repository_full_name' => $live->repository_full_name, 'branch' => $live->branch,
                    'health_check_path' => $live->health_check_path,
                ]);
                $stage->forceFill(['staging_for_id' => $live->id, 'database_choice' => AppDatabaseProvisioner::choiceForStaging($live), 'php_version' => $live->php_version,
                    'php_memory_limit' => $live->php_memory_limit, 'build_command' => $live->build_command, 'start_command' => $live->start_command,
                    'build_with' => $live->build_with, 'dockerfile_path' => $live->dockerfile_path, 'container_port' => $live->container_port,
                    'web_directory' => $live->web_directory, 'repository_token' => GitCredentials::token($live)])->save();
            }
            $live->forceFill(['auto_deploy' => false])->save();

            return $stage;
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Staging site ready to configure.']);

        return to_route('apps.show', $stage);
    }

    public function promote(Request $request, Application $app, QueueDeployment $queue): RedirectResponse
    {
        Gate::authorize('deploy', $app);
        $data = $request->validate(['deployment' => ['required', 'ulid']]);
        $stage = Application::query()->where('team_id', $app->team_id)->where('staging_for_id', $app->id)->firstOrFail();
        Gate::authorize('view', $stage);
        Gate::authorize('deploy', $stage);
        $release = $stage->deployments()->latest('id')->first();
        if ($release === null || $release->ulid !== $data['deployment'] || $release->status !== DeploymentStatus::Completed) {
            throw ValidationException::withMessages(['staging' => 'Refresh and select the latest successful staging deployment.']);
        }
        $snapshot = $release->template_release;
        if ($app->isTemplate()) {
            if ($stage->templateInstall?->template_id !== $app->templateInstall?->template_id || ! is_array($snapshot)) {
                throw ValidationException::withMessages(['staging' => 'Deploy the matching template to staging before promoting.']);
            }
            // Compose expands placeholders using the live environment on its own server.
            preg_match_all('/(?<!\$)\$\{([A-Z_][A-Z0-9_]*)\}/', $snapshot['compose'], $matches);
            $keys = $app->production()->variables()->pluck('key')->all();
            $missing = array_diff($matches[1], $keys, ['UPENTRA_PORT', 'UPENTRA_DOMAIN', 'UPENTRA_URL']);
            if ($missing !== []) {
                throw ValidationException::withMessages(['staging' => 'Configure these live environment variables first: '.implode(', ', array_unique($missing)).'.']);
            }
        } elseif ($stage->repository_url !== $app->repository_url || ! preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', (string) $release->commit_sha)) {
            throw ValidationException::withMessages(['staging' => 'Deploy a Git commit from the live repository to staging first.']);
        }

        $queue->handle($app, 'promotion', $request->user(), $app->isTemplate() ? null : $release->commit_sha,
            "Promoted staging deployment {$release->ulid}", templateRelease: $app->isTemplate() ? $snapshot : null);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Approved staging release queued for live deployment.']);

        return to_route('apps.show', $app);
    }
}
