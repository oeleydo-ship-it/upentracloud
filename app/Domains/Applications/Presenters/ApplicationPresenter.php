<?php

declare(strict_types=1);

namespace App\Domains\Applications\Presenters;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Deployments\Services\ReleaseHistory;
use App\Domains\Domains\Models\Domain;
use App\Models\User;

/** Public fields only: never the webhook secret, the deploy private key, or env values for Viewers. */
final class ApplicationPresenter
{
    public function __construct(private readonly ReleaseHistory $releases) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Application $app): array
    {
        $latest = $app->deployments()->latest('id')->first(['status']);

        return [
            'ulid' => $app->ulid,
            'name' => $app->name,
            'slug' => $app->slug,
            'type' => $app->type->value,
            'typeLabel' => ($app->detected_type ?? $app->type)->label(),
            'repository' => $app->repository_full_name ?? $app->repository_url,
            'branch' => $app->branch,
            'server' => ['ulid' => $app->server->ulid, 'name' => $app->server->name],
            'latestStatus' => $latest?->status->value,
            'url' => $this->url($app),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Application $app): array
    {
        return [
            ...$this->summary($app),
            'detectedType' => $app->detected_type?->value,
            'repositoryUrl' => $app->repository_url,
            'repositoryProvider' => $app->repository_provider,
            'autoDeploy' => $app->auto_deploy,
            'healthCheckPath' => $app->health_check_path,
            'deployKey' => $app->deploy_key_public,
            'webhookUrl' => url("/webhooks/github/{$app->ulid}"),
            'serverIp' => $app->server->ipv4,
            'template' => $app->isTemplate() && $app->templateInstall !== null ? [
                'name' => $app->templateInstall->template->name,
                'slug' => $app->templateInstall->template->slug,
                'version' => $app->templateInstall->template_version,
            ] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function latestDeployment(Application $app): ?array
    {
        $deployment = $app->deployments()->latest('id')->first();

        return $deployment === null ? null : [
            ...$this->deployment($deployment),
            'stages' => $deployment->stages()->get()->map(fn (DeploymentStage $stage) => [
                'stage' => $stage->stage->value,
                'status' => $stage->status->value,
                'output' => $stage->output,
            ])->values()->all(),
        ];
    }

    /** @return list<array<string, mixed>> the last 20 deployments, newest first */
    public function deployments(Application $app): array
    {
        $kept = $this->releases->kept($app);
        $live = $this->releases->live($app)?->release_path;

        return array_values($app->deployments()->latest('id')->limit(20)->get()
            ->map(fn (Deployment $d) => [
                ...$this->deployment($d),
                'canRollback' => ! $app->isTemplate() && $d->status === DeploymentStatus::Completed
                    && $d->release_path !== null && $d->release_path !== $live && in_array($d->release_path, $kept, true),
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    public function domains(Application $app): array
    {
        return array_values($app->domains()->orderByRaw("kind = 'platform' desc")->orderBy('id')->get()
            ->map(fn (Domain $d) => [
                'ulid' => $d->ulid,
                'hostname' => $d->hostname,
                'kind' => $d->kind,
                'verified' => $d->verified_at !== null,
                'certificateStatus' => $d->certificate_status,
                'certificateExpiresAt' => $d->certificate_expires_at?->toIso8601String(),
                'failureReason' => $d->failure_reason,
            ])->all());
    }

    /**
     * @return list<array{key: string, value: string|null, masked: bool}>
     */
    public function environment(Application $app, bool $withValues): array
    {
        return array_values($app->production()->variables()->get()
            ->map(fn (EnvironmentVariable $v) => [
                'key' => $v->key,
                'value' => $withValues ? $v->value : null,
                'masked' => ! $withValues,
            ])->all());
    }

    /** @return array<string, mixed> */
    private function deployment(Deployment $deployment): array
    {
        return [
            'ulid' => $deployment->ulid,
            'status' => $deployment->status->value,
            'trigger' => $deployment->trigger,
            'branch' => $deployment->branch,
            'commitSha' => $deployment->commit_sha,
            'commitMessage' => $deployment->commit_message,
            'failureReason' => $deployment->failure_reason,
            'by' => $deployment->triggered_by !== null ? User::query()->whereKey($deployment->triggered_by)->value('name') : null,
            'createdAt' => $deployment->created_at?->toIso8601String(),
            'startedAt' => $deployment->started_at?->toIso8601String(),
            'finishedAt' => $deployment->finished_at?->toIso8601String(),
        ];
    }

    private function url(Application $app): ?string
    {
        $domain = $app->domains()->whereNotNull('verified_at')->orderByRaw("kind = 'custom' desc")->orderByRaw("certificate_status in ('issued', 'cloudflare') desc")->orderBy('id')->first();

        return $domain === null ? null : (in_array($domain->certificate_status, ['issued', 'cloudflare'], true) ? 'https://' : 'http://').$domain->hostname;
    }
}
