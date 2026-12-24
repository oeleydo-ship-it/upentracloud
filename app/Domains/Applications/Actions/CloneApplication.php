<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\CloneApplicationJob;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Support\GitCredentials;
use App\Domains\Domains\Actions\AddDomain;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clones an existing site (files + .env + configuration) to the same server or another
 * ready server on the same team, optionally attaching a custom domain, with zero downtime.
 */
final class CloneApplication
{
    public function __construct(
        private readonly CreateApplication $createApplication,
        private readonly AddDomain $addDomain,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, server: string, domain?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $user, Application $source, array $input): Application
    {
        $source->loadMissing(['server', 'templateInstall']);

        if ($source->server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server' => "Source server {$source->server->name} must be ready before cloning."]);
        }

        $targetServer = Server::withoutTeamScope()
            ->where('team_id', $team->id)
            ->where('ulid', $input['server'])
            ->first();

        if ($targetServer === null) {
            throw ValidationException::withMessages(['server' => 'Choose a server belonging to this team.']);
        }

        if ($targetServer->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server' => "Target server {$targetServer->name} must be ready before cloning."]);
        }

        $customDomain = isset($input['domain']) && trim($input['domain']) !== ''
            ? AddDomain::normalize($input['domain'])
            : null;

        [$target, $deployment] = DB::transaction(function () use ($team, $user, $source, $targetServer, $input, $customDomain): array {
            $effectiveType = ($source->effectiveType() ?? $source->type)->value;

            $target = $this->createApplication->handle($team, $user, [
                'name' => $input['name'],
                'server' => $targetServer->ulid,
                'type' => $source->isTemplate() ? AppType::Docker->value : $effectiveType,
                'source' => $source->source,
                'repository_url' => $source->repository_url,
                'repository_full_name' => $source->repository_full_name,
                'branch' => $source->branch ?: 'main',
            ]);

            $target->forceFill([
                'database_choice' => $source->database_choice,
                'detected_type' => $source->detected_type?->value,
                'php_version' => $source->phpVersion(),
                'php_memory_limit' => $source->php_memory_limit,
                'web_directory' => $source->web_directory,
                'health_check_path' => $source->health_check_path,
                'client_max_body_size' => $source->client_max_body_size,
                'proxy_read_timeout' => $source->proxy_read_timeout,
                'force_https' => $source->force_https,
                'security_headers' => $source->security_headers,
                'deploy_script' => $source->deploy_script,
                'repository_token' => GitCredentials::token($source),
                'build_command' => $source->build_command,
                'start_command' => $source->start_command,
                'build_with' => $source->build_with,
                'dockerfile_path' => $source->dockerfile_path,
                'container_port' => $source->container_port,
                'laravel_services' => $source->laravel_services,
                'laravel_plugins' => $source->laravel_plugins,
            ])->save();

            if ($source->isTemplate() && $source->templateInstall !== null) {
                TemplateInstall::query()->create([
                    'team_id' => $team->id,
                    'application_id' => $target->id,
                    'template_id' => $source->templateInstall->template_id,
                    'template_version' => $source->templateInstall->template_version,
                    'compose' => $source->templateInstall->compose,
                ]);
            }

            if ($customDomain !== null) {
                $this->addDomain->handle($target, $customDomain);
            }

            // Copy all production environment variables from source to target.
            $targetEnv = $target->production();
            $primaryHost = $customDomain
                ?? $target->domains()->orderByDesc('is_primary')->first()?->hostname;

            foreach ($source->production()->variables()->get() as $var) {
                $value = (string) $var->value;
                if ($var->key === 'APP_URL' && $primaryHost !== null) {
                    $value = "https://{$primaryHost}";
                }

                EnvironmentVariable::query()->updateOrCreate(
                    ['environment_id' => $targetEnv->id, 'key' => $var->key],
                    ['value' => $value],
                );
            }

            $deployment = Deployment::query()->create([
                'team_id' => $team->id,
                'application_id' => $target->id,
                'triggered_by' => $user->id,
                'trigger' => 'clone',
                'status' => DeploymentStatus::Queued,
                'branch' => $target->branch ?: 'main',
                'commit_message' => "Cloned from {$source->name} ({$source->server->name} → {$targetServer->name})",
            ]);

            return [$target, $deployment];
        });

        $this->audit->record('app.clone_started', $target, [
            'source_app' => $source->ulid,
            'source_server' => $source->server->ulid,
            'target_server' => $targetServer->ulid,
            'domain' => $customDomain,
        ]);

        CloneApplicationJob::dispatch($source->id, $target->id, $deployment->id, $user->id);

        return $target;
    }
}
