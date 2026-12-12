<?php

declare(strict_types=1);

namespace App\Domains\Applications\Presenters;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Applications\Services\AppDashboards;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Applications\Services\PhpRuntimeService;
use App\Domains\BuildBoost\Presenters\BuildBoostPresenter;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Deployments\Services\ReleaseHistory;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Domains\Services\ProxiedOwnershipCheck;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Monitoring\Services\UptimeReport;
use App\Domains\WordPressSecurity\Services\WordPressApps;
use App\Models\User;
use Closure;

/** Public fields only: never the webhook secret, the deploy private key, or env values for Viewers. */
final class ApplicationPresenter
{
    public function __construct(
        private readonly ReleaseHistory $releases,
        private readonly BuildBoostPresenter $boost,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Application $app): array
    {
        $latest = $app->deployments()->latest('id')->first(['status']);
        $template = $app->isTemplate() && $app->templateInstall !== null ? [
            'name' => $app->templateInstall->template->name,
            'slug' => $app->templateInstall->template->slug,
            'version' => $app->templateInstall->template_version,
        ] : null;

        return [
            'ulid' => $app->ulid,
            'name' => $app->name,
            'slug' => $app->slug,
            'source' => $app->source,
            'type' => $app->type->value,
            'typeLabel' => ($app->detected_type ?? $app->type)->label(),
            'repository' => $app->repository_full_name ?? $app->repository_url,
            'branch' => $app->branch,
            'template' => $template,
            'maintenanceMode' => $app->maintenance_mode,
            'server' => ['ulid' => $app->server->ulid, 'name' => $app->server->name],
            'latestStatus' => $latest?->status->value,
            'url' => $this->url($app),
            'uptime' => app(UptimeReport::class)->summary($app),
        ];
    }

    /**
     * Website uptime for the app page.
     *
     * @return array<string, mixed>
     */
    public function uptime(Application $app): array
    {
        return app(UptimeReport::class)->full($app);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Application $app, bool $withSecrets = false): array
    {
        $effective = $app->effectiveType() ?? $app->type;
        $usesDocker = $app->runsInDocker($effective);

        return [
            ...$this->summary($app),
            // Shows the Security tab (WordPress and WooCommerce template apps only).
            'wordpress' => app(WordPressApps::class)->isWordPress($app),
            'detectedType' => $app->detected_type?->value,
            'repositoryUrl' => $app->repository_url,
            'repositoryProvider' => $app->repository_provider,
            // Write-only: only whether one is saved, never the token.
            'hasRepositoryToken' => $app->getRawOriginal('repository_token') !== null,
            'autoDeploy' => $app->auto_deploy,
            // Pushed to the branch while deploys are manual, and not deployed yet.
            'pendingCommit' => $app->pending_commit_sha !== null ? [
                'sha' => $app->pending_commit_sha,
                'shortSha' => substr($app->pending_commit_sha, 0, 7),
                'message' => $app->pending_commit_message,
                'pushedAt' => $app->pending_commit_at?->toIso8601String(),
            ] : null,
            'webDirectory' => $app->web_directory,
            'healthCheckPath' => $app->health_check_path,
            'deployScript' => $app->deploy_script,
            'buildCommand' => $app->build_command,
            'startCommand' => $app->start_command,
            'buildWith' => $app->build_with ?? 'toolchain',
            'dockerfilePath' => $app->dockerfile_path,
            'containerPort' => $app->container_port,
            'phpSupported' => PhpRuntimeService::supports($app),
            'phpMode' => ! $app->isTemplate() ? 'native' : (PhpRuntimeService::supports($app) ? 'docker' : 'none'),
            'phpVersions' => PhpRuntimeService::allowedVersions($app),
            'phpMemoryLimits' => PhpRuntimeService::MEMORY_LIMITS,
            'installedPhpVersions' => collect($app->server->php_inventory ?? [])
                ->pluck('version')
                ->filter(fn ($v): bool => is_string($v) && $v !== '')
                ->values()
                ->all(),
            'phpVersion' => $app->php_version,
            'phpMemoryLimit' => $app->php_memory_limit,
            'clientMaxBodySize' => $app->client_max_body_size ?: '64m',
            'proxyReadTimeout' => $app->proxy_read_timeout > 0 ? $app->proxy_read_timeout : 300,
            'forceHttps' => $app->force_https,
            // "Disable Upentra Preview URL" on the Domains tab.
            'previewUrl' => [
                'disabled' => PreviewUrl::hidden($app),
                'canDisable' => PreviewUrl::reason($app) === null,
                'reason' => PreviewUrl::reason($app),
            ],
            'securityHeaders' => $app->security_headers,
            'maintenanceMode' => $app->maintenance_mode,
            'basicAuthEnabled' => $app->basic_auth_enabled,
            'basicAuthUser' => $app->basic_auth_user,
            'hasBasicAuthPassword' => $app->basic_auth_password_hash !== null && $app->basic_auth_password_hash !== '',
            'appPath' => $app->path(),
            'composeProject' => $usesDocker ? $app->composeProject($app->active_color) : null,
            'database' => $this->databaseSummary($app, $withSecrets),
            'adminLogin' => $this->adminLogin($app, $withSecrets),
            'deployKey' => $app->deploy_key_public,
            'webhookUrl' => url("/webhooks/github/{$app->ulid}"),
            'serverIp' => $app->server->ipv4,
            'laravelServices' => [
                'queue' => (bool) ($app->laravel_services['queue'] ?? false),
                'horizon' => (bool) ($app->laravel_services['horizon'] ?? false),
                'reverb' => (bool) ($app->laravel_services['reverb'] ?? false),
                'reverbPort' => $app->laravel_services['reverb_port'] ?? null,
            ],
            // Horizon and Pulse logins. The password itself is fetched on demand from apps.laravel.dashboard.credentials.
            'laravelDashboards' => $this->dashboards($app),
            'laravelPlugins' => $app->laravel_plugins ?? [],
            'laravelPluginCatalog' => app(LaravelAppSetup::class)->catalogFor($app),
        ];
    }

    /**
     * Returns resolved database connection details for both Marketplace templates and Git apps.
     * Passwords are included only when `$withSecrets` is true.
     *
     * @return array{connection: string|null, host: string|null, port: string|null, database: string|null, username: string|null, password: string|null}|null
     */
    private function databaseSummary(Application $app, bool $withSecrets): ?array
    {
        /** @var array<string, string> $vars */
        $vars = $app->production()->variables()->pluck('value', 'key')->all();

        $detected = $app->isTemplate() && $app->templateInstall !== null
            ? app(AppDatabaseProvisioner::class)->detectFromCompose($app->templateInstall->compose, $vars)
            : null;

        $connection = $vars['DB_CONNECTION'] ?? ($detected['connection'] ?? null);
        $host = $vars['DB_HOST'] ?? ($detected['host'] ?? null);
        $port = $vars['DB_PORT'] ?? (isset($detected['port']) ? (string) $detected['port'] : null);
        $database = $vars['DB_DATABASE'] ?? ($detected['database'] ?? null);
        $username = $vars['DB_USERNAME'] ?? ($detected['username'] ?? null);
        $password = $withSecrets ? ($vars['DB_PASSWORD'] ?? ($detected['password'] ?? null)) : null;

        if ($database === null && $username === null && $password === null && ! isset($vars['DATABASE_URL'])) {
            return null;
        }

        return [
            'connection' => $connection,
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * How to sign in to a marketplace app: the admin account Upentra set up at install, or a
     * note that the app asks for its first account on the first visit. Installs made before
     * logins were stored are filled from the template and the app's current variables. The
     * password is included only when `$withSecrets` is true.
     *
     * @return array{setup: string, url: string|null, username: string|null, usernameLabel: string, password: string|null, hasPassword: bool, passwordLabel: string, note: string|null}|null
     */
    private function adminLogin(Application $app, bool $withSecrets): ?array
    {
        $install = $app->isTemplate() ? $app->templateInstall : null;

        if ($install === null) {
            return null;
        }

        $login = $install->admin_login;

        if ($login === null) {
            /** @var array<string, string> $vars */
            $vars = $app->production()->variables()->pluck('value', 'key')->all();
            $login = app(AdminLogin::class)->render(
                $install->template->admin_login,
                [...$vars, ...app(ComposeRenderer::class)->reserved($app)],
            );
        }

        if ($login === null) {
            return null;
        }

        $base = $this->url($app);

        return [
            'setup' => (string) ($login['setup'] ?? AdminLogin::CREDENTIALS),
            'url' => $base === null ? null : rtrim($base, '/').($login['login_path'] ?? '/'),
            'username' => $login['username'] ?? null,
            'usernameLabel' => (string) ($login['username_label'] ?? 'Username'),
            'password' => $withSecrets ? ($login['password'] ?? null) : null,
            'hasPassword' => ($login['password'] ?? null) !== null,
            'passwordLabel' => (string) ($login['password_label'] ?? 'Password'),
            'note' => $login['note'] ?? null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function latestDeployment(Application $app): ?array
    {
        $deployment = $app->deployments()->latest('id')->first();

        return $deployment === null ? null : [
            ...$this->deployment($deployment, $app),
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
        return array_values($app->deployments()->with('buildMachine')->latest('id')->limit(20)->get()
            ->map($this->deploymentRow($app))->all());
    }

    /**
     * Presents one deployment of $app with its rollback flag. The kept and live
     * releases are read once, so the closure is cheap to map over a page.
     *
     * @return Closure(Deployment): array<string, mixed>
     */
    public function deploymentRow(Application $app): Closure
    {
        $kept = $this->releases->kept($app);
        $live = $this->releases->live($app)?->release_path;

        return fn (Deployment $d): array => [
            ...$this->deployment($d, $app),
            'canRollback' => ! $app->isTemplate() && $d->status === DeploymentStatus::Completed
                && $d->release_path !== null && $d->release_path !== $live && in_array($d->release_path, $kept, true),
        ];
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
                'behindCloudflare' => $d->behind_cloudflare,
                // Published in DNS by the customer, so not a secret.
                'txtRecord' => $d->verified_at === null ? ProxiedOwnershipCheck::txtRecord($d) : null,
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
    private function deployment(Deployment $deployment, Application $app): array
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
            'buildBoost' => $this->boost->machine($deployment->buildMachine),
            'boostRetry' => $this->boost->retry($app, $deployment),
        ];
    }

    /**
     * @return array<string, array{url: string|null, username: string|null, hasPassword: bool}|null>
     */
    private function dashboards(Application $app): array
    {
        $url = $this->url($app);
        $dashboards = [];

        foreach (AppDashboards::NAMES as $name) {
            $dashboards[$name] = AppDashboards::enabled($app, $name)
                ? [
                    'url' => $url !== null ? rtrim($url, '/').'/'.$name : null,
                    'username' => AppDashboards::username($app, $name),
                    'hasPassword' => AppDashboards::password($app, $name) !== null,
                ]
                : null;
        }

        return $dashboards;
    }

    private function url(Application $app): ?string
    {
        $domain = PreviewUrl::served($app->domains()->getQuery(), $app)->whereNotNull('verified_at')->orderByRaw("kind = 'custom' desc")->orderByRaw("certificate_status in ('issued', 'cloudflare') desc")->orderBy('id')->first();

        return $domain === null ? null : (in_array($domain->certificate_status, ['issued', 'cloudflare'], true) ? 'https://' : 'http://').$domain->hostname;
    }
}
