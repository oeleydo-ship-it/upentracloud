<?php

declare(strict_types=1);

namespace App\Domains\Applications\Presenters;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;

/** Public fields only: never the webhook secret, the deploy private key, or env values for Viewers. */
final class ApplicationPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function summary(Application $app): array
    {
        return [
            'ulid' => $app->ulid,
            'name' => $app->name,
            'slug' => $app->slug,
            'type' => $app->type->value,
            'typeLabel' => ($app->effectiveType() ?? $app->type)->label(),
            'repository' => $app->repository_full_name ?? $app->repository_url,
            'branch' => $app->branch,
            'server' => ['ulid' => $app->server->ulid, 'name' => $app->server->name],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Application $app): array
    {
        return [
            ...$this->summary($app),
            'repositoryUrl' => $app->repository_url,
            'autoDeploy' => $app->auto_deploy,
            'healthCheckPath' => $app->health_check_path,
            'deployKey' => $app->deploy_key_public,
            'webhookUrl' => url("/webhooks/github/{$app->ulid}"),
        ];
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
}
