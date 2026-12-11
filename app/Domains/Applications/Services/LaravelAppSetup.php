<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Scheduling\Actions\DeleteWorker;
use App\Domains\Scheduling\Actions\SaveWorker;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manages Laravel-specific runtime services (Queue, Horizon, Reverb) and Composer plugins
 * both before first deployment (queued in app config) and live on deployed releases.
 */
final class LaravelAppSetup
{
    public const PACKAGE_REGEX = '/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/';

    /** @var array<string, array{name: string, description: string, install: string}> */
    public const PLUGINS = [
        'laravel/telescope' => [
            'name' => 'Laravel Telescope',
            'description' => 'Debug assistant for requests, queries, jobs, and logs.',
            'install' => 'php artisan telescope:install --no-interaction || true; php artisan migrate --force || true',
        ],
        'laravel/pulse' => [
            'name' => 'Laravel Pulse',
            'description' => 'Real-time application performance & server metrics.',
            // Gate and tables come from AppDashboards::installScript('pulse'), appended by installPlugin.
            'install' => '',
        ],
        'laravel/sanctum' => [
            'name' => 'Laravel Sanctum',
            'description' => 'Lightweight API token and SPA authentication.',
            'install' => 'php artisan install:api --no-interaction || true',
        ],
        'laravel/octane' => [
            'name' => 'Laravel Octane',
            'description' => 'High-performance application server (FrankenPHP / Swoole).',
            'install' => '',
        ],
        'spatie/laravel-permission' => [
            'name' => 'Spatie Permission',
            'description' => 'Role and permission management for Laravel.',
            'install' => 'php artisan vendor:publish --provider="Spatie\\\\Permission\\\\PermissionServiceProvider" --no-interaction || true; php artisan migrate --force || true',
        ],
    ];

    public function __construct(
        private readonly SaveWorker $saveWorker,
        private readonly DeleteWorker $deleteWorker,
        private readonly SyncWorkers $syncWorkers,
        private readonly TaskRunner $tasks,
        private readonly AuditLogger $audit,
        private readonly SiteRefresher $sites,
    ) {}

    /** Gives a dashboard (horizon or pulse) a username and password when it has none yet. */
    public function ensureDashboardCredentials(Application $app, string $name): void
    {
        if (AppDashboards::username($app, $name) !== null && AppDashboards::password($app, $name) !== null) {
            return;
        }

        $app->forceFill([
            "{$name}_user" => AppDashboards::username($app, $name) ?? $name,
            "{$name}_password" => Str::password(24, symbols: false),
        ])->save();
    }

    /**
     * Replaces a dashboard's password. On a live app it also installs the dashboard's gate in the
     * current release and reinstalls the nginx site, so the new login works without a redeploy.
     *
     * @throws ValidationException
     */
    public function regenerateDashboardPassword(Application $app, string $name, ?User $by = null): string
    {
        $label = AppDashboards::label($name);

        if (! $this->isLaravel($app) || ! AppDashboards::enabled($app, $name)) {
            throw ValidationException::withMessages(['runtime' => "Enable Laravel {$label} first."]);
        }

        $app->forceFill([
            "{$name}_user" => AppDashboards::username($app, $name) ?? $name,
            "{$name}_password" => Str::password(24, symbols: false),
        ])->save();

        $this->audit->record("app.{$name}_password_regenerated", $app);

        if (! $this->isLive($app) || $app->server->status !== ServerStatus::Ready) {
            return "New {$label} password saved. It takes effect on the next deployment.";
        }

        $this->applyDashboardOnLive($app, $name, $by);

        return "New {$label} password is live.";
    }

    /** Shell for the Laravel install step: every enabled dashboard's gate provider. */
    public function dashboardInstallScript(Application $app): ?string
    {
        $scripts = array_map(AppDashboards::installScript(...), AppDashboards::enabledNames($app));

        return $scripts === [] ? null : implode("\n", $scripts);
    }

    public function isLaravel(Application $app): bool
    {
        return ($app->effectiveType() ?? $app->type) === AppType::Laravel
            || $app->detected_type === AppType::Laravel;
    }

    public function isLive(Application $app): bool
    {
        return $app->deployments()->where('status', DeploymentStatus::Completed)->exists();
    }

    /**
     * @return list<array{package: string, name: string, description: string, installed: bool}>
     */
    public function catalogFor(Application $app): array
    {
        $installed = $app->laravel_plugins ?? [];
        $list = [];

        foreach (self::PLUGINS as $package => $meta) {
            $list[] = [
                'package' => $package,
                'name' => $meta['name'],
                'description' => $meta['description'],
                'installed' => in_array($package, $installed, true),
            ];
        }

        return $list;
    }

    /**
     * Packages to ensure are installed via Composer during a Laravel deployment.
     *
     * @return list<string>
     */
    public function packagesForDeploy(Application $app): array
    {
        $packages = $app->laravel_plugins ?? [];
        $services = $app->laravel_services ?? [];

        if (($services['horizon'] ?? false) === true) {
            $packages[] = 'laravel/horizon';
        }
        if (($services['reverb'] ?? false) === true) {
            $packages[] = 'laravel/reverb';
        }

        return array_values(array_unique(array_filter(
            $packages,
            // laravel_plugins is a JSON column and these names reach `composer require`: check the type at runtime.
            static fn (mixed $pkg): bool => is_string($pkg) && preg_match(self::PACKAGE_REGEX, $pkg) === 1, // @phpstan-ignore function.alreadyNarrowedType
        )));
    }

    /**
     * Enable or disable a Laravel service (`queue`, `horizon`, or `reverb`).
     *
     * @throws ValidationException
     */
    public function toggleService(Application $app, string $service, bool $enabled, ?User $by = null): string
    {
        if (! $this->isLaravel($app)) {
            throw ValidationException::withMessages(['runtime' => 'Laravel services are only available for Laravel apps.']);
        }

        if (! in_array($service, ['queue', 'horizon', 'reverb'], true)) {
            throw ValidationException::withMessages(['service' => 'Unsupported Laravel service.']);
        }

        $services = $app->laravel_services ?? [];
        $services[$service] = $enabled;

        if ($service === 'reverb' && $enabled && empty($services['reverb_port'])) {
            $services['reverb_port'] = $this->allocateReverbPort($app);
        }

        $app->forceFill(['laravel_services' => $services])->save();

        if ($enabled && $service === 'horizon') {
            $this->ensureEnvDefaults($app, ['QUEUE_CONNECTION' => 'redis']);
            $this->ensureDashboardCredentials($app, 'horizon');
        }

        if ($enabled && $service === 'reverb') {
            $port = (int) ($services['reverb_port'] ?? 8080);
            $this->ensureReverbEnv($app, $port);
        }

        $live = $this->isLive($app) && $app->server->status === ServerStatus::Ready;

        if (! $live) {
            $this->audit->record('app.laravel_service_queued', $app, ['service' => $service, 'enabled' => $enabled]);

            return $enabled
                ? ucfirst($service).' enabled and queued for the next deployment.'
                : ucfirst($service).' disabled.';
        }

        if ($enabled) {
            if ($service === 'horizon') {
                $this->runComposerInstallOnLive($app, 'laravel/horizon', AppDashboards::installScript('horizon'), $by);
                $this->refreshSite($app);
            } elseif ($service === 'reverb') {
                $this->runComposerInstallOnLive($app, 'laravel/reverb', 'php artisan reverb:install --no-interaction || true', $by);
            }

            $this->ensureWorker($app, $service, (int) ($services['reverb_port'] ?? 8080), $by);
            $this->audit->record('app.laravel_service_enabled', $app, ['service' => $service]);

            return ucfirst($service).' installed and started via Supervisor.';
        }

        $this->removeWorker($app, $service, $by);
        if ($service === 'horizon') {
            // Drops the /horizon location and its htpasswd file.
            $this->refreshSite($app);
        }
        $this->audit->record('app.laravel_service_disabled', $app, ['service' => $service]);

        return ucfirst($service).' stopped and removed from Supervisor.';
    }

    /**
     * Install a Composer plugin for a Laravel app (immediately if live, or queued for next deploy).
     *
     * @throws ValidationException
     */
    public function installPlugin(Application $app, string $package, ?User $by = null): string
    {
        if (! $this->isLaravel($app)) {
            throw ValidationException::withMessages(['runtime' => 'Laravel plugins are only available for Laravel apps.']);
        }

        $package = strtolower(trim($package));
        if (preg_match(self::PACKAGE_REGEX, $package) !== 1) {
            throw ValidationException::withMessages(['package' => 'Enter a valid Composer package like laravel/telescope.']);
        }

        $plugins = $app->laravel_plugins ?? [];
        if (! in_array($package, $plugins, true)) {
            $plugins[] = $package;
            $app->forceFill(['laravel_plugins' => array_values($plugins)])->save();
        }

        if ($package === 'laravel/pulse') {
            $this->ensureDashboardCredentials($app, 'pulse');
        }

        if (! $this->isLive($app) || $app->server->status !== ServerStatus::Ready) {
            $this->audit->record('app.laravel_plugin_queued', $app, ['package' => $package]);

            return "{$package} queued — it will be installed automatically on the next deployment.";
        }

        $postInstall = self::PLUGINS[$package]['install'] ?? '';
        if ($package === 'laravel/pulse') {
            $postInstall = trim($postInstall."\n".AppDashboards::installScript('pulse'));
        }
        $this->runComposerInstallOnLive($app, $package, $postInstall, $by);
        if ($package === 'laravel/pulse') {
            $this->refreshSite($app);
        }
        $this->audit->record('app.laravel_plugin_installed', $app, ['package' => $package]);

        return "{$package} installed on {$app->server->name}.";
    }

    /**
     * Called after ActivateStage succeeds to ensure all enabled Laravel services have Supervisor workers running.
     */
    public function syncEnabledServices(Application $app, ?User $by = null): void
    {
        if (! $this->isLaravel($app)) {
            return;
        }

        $services = $app->laravel_services ?? [];
        $changed = false;

        foreach (['queue', 'horizon', 'reverb'] as $service) {
            if (($services[$service] ?? false) !== true) {
                continue;
            }

            $command = $this->commandFor($service, (int) ($services['reverb_port'] ?? 8080));
            $exists = Worker::withoutTeamScope()
                ->where('application_id', $app->id)
                ->where('command', $command)
                ->exists();

            if (! $exists) {
                $worker = new Worker(['team_id' => $app->team_id, 'server_id' => $app->server_id]);
                $worker->fill([
                    'application_id' => $app->id,
                    'command' => $command,
                    'directory' => $app->path().'/current',
                    'processes' => 1,
                ])->save();
                $changed = true;
            }
        }

        if ($changed && $app->server->status === ServerStatus::Ready) {
            $this->syncWorkers->handle($app->server, $by);
        }
    }

    /**
     * Ensures a Laravel app has a valid APP_KEY and production defaults before deployment.
     *
     * @return bool true when one or more environment variables were created or filled
     */
    public function ensureLaravelEnvDefaults(Application $app): bool
    {
        $env = $app->production();
        $changed = false;

        $appKey = $env->variables()->where('key', 'APP_KEY')->first();
        if ($appKey === null || trim((string) $appKey->value) === '') {
            $generated = 'base64:'.base64_encode(random_bytes(32));
            if ($appKey === null) {
                EnvironmentVariable::query()->create([
                    'environment_id' => $env->id,
                    'key' => 'APP_KEY',
                    'value' => $generated,
                    'is_secret' => true,
                ]);
            } else {
                $appKey->forceFill(['value' => $generated, 'is_secret' => true])->save();
            }
            $changed = true;
        }

        $domain = $app->domains()->orderByDesc('is_primary')->first()?->hostname;
        $defaults = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
        ];
        if ($domain !== null && $domain !== '') {
            $defaults['APP_URL'] = "https://{$domain}";
        }

        foreach ($defaults as $key => $value) {
            $existing = $env->variables()->where('key', $key)->first();
            if ($existing === null) {
                EnvironmentVariable::query()->create([
                    'environment_id' => $env->id,
                    'key' => $key,
                    'value' => $value,
                    'is_secret' => false,
                ]);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Puts the dashboard's gate into the live release and reinstalls the nginx site, so the
     * dashboard is guarded only by its username and password, without a redeploy.
     *
     * @throws ValidationException
     */
    private function applyDashboardOnLive(Application $app, string $name, ?User $by): void
    {
        $label = AppDashboards::label($name);
        $script = implode("\n", [
            'set -euo pipefail',
            'cd '.Shell::quote($app->path().'/current'),
            AppDashboards::installScript($name),
            'php artisan optimize:clear >/dev/null 2>&1 || true',
            'php artisan optimize >/dev/null 2>&1 || true',
        ]);

        try {
            $task = $this->tasks->run($app->server, "Protect {$label} on {$app->name}", $script, $by, 120);
        } catch (SshException $e) {
            throw ValidationException::withMessages(['runtime' => $e->getMessage()]);
        }

        if ($task->status !== ServerTaskStatus::Finished) {
            throw ValidationException::withMessages(['runtime' => "Could not install the {$label} gate on {$app->server->name}. Check the Server Logs."]);
        }

        $this->refreshSite($app);
    }

    private function refreshSite(Application $app): void
    {
        try {
            $this->sites->refresh($app);
        } catch (SshException|\RuntimeException $e) {
            throw ValidationException::withMessages(['runtime' => 'Saved, but nginx was not updated: '.$e->getMessage()]);
        }
    }

    private function commandFor(string $service, int $reverbPort, ?Application $app = null): string
    {
        $php = $app !== null
            ? PhpVersionManager::binaryFor($app->phpVersion())
            : 'php8.4';

        return match ($service) {
            'queue' => "{$php} artisan queue:work --sleep=3 --tries=3 --max-time=3600",
            'horizon' => "{$php} artisan horizon",
            'reverb' => "{$php} artisan reverb:start --host=127.0.0.1 --port={$reverbPort}",
            default => throw new \InvalidArgumentException("Unknown service {$service}"),
        };
    }

    private function workerPattern(string $service): string
    {
        return match ($service) {
            'queue' => '%artisan queue:work%',
            'horizon' => '%artisan horizon%',
            'reverb' => '%artisan reverb:start%',
            default => throw new \InvalidArgumentException("Unknown service {$service}"),
        };
    }

    private function ensureWorker(Application $app, string $service, int $reverbPort, ?User $by): void
    {
        $command = $this->commandFor($service, $reverbPort, $app);
        $existing = Worker::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('command', 'like', $this->workerPattern($service))
            ->first();

        if ($existing !== null) {
            $this->syncWorkers->handle($app->server, $by);

            return;
        }

        $this->saveWorker->handle($app->server, [
            'command' => $command,
            'processes' => 1,
            'application' => $app->ulid,
        ], by: $by);
    }

    private function removeWorker(Application $app, string $service, ?User $by): void
    {
        $workers = Worker::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('command', 'like', $this->workerPattern($service))
            ->get();

        foreach ($workers as $worker) {
            $this->deleteWorker->handle($worker, $by);
        }
    }

    private function runComposerInstallOnLive(Application $app, string $package, string $postInstall, ?User $by): void
    {
        $current = Shell::quote($app->path().'/current');
        $pkg = Shell::quote($package);
        $check = Shell::quote('"'.$package.'"');

        $script = implode("\n", array_filter([
            'set -euo pipefail',
            "cd {$current}",
            "if ! grep -qF {$check} composer.json 2>/dev/null; then",
            "    composer require {$pkg} --no-interaction",
            'fi',
            $postInstall !== '' ? $postInstall : null,
            'php artisan optimize:clear || true',
        ]));

        try {
            $task = $this->tasks->run($app->server, "Install {$package} on {$app->name}", $script, $by, 300);
        } catch (SshException $e) {
            throw ValidationException::withMessages(['runtime' => $e->getMessage()]);
        }

        if ($task->status !== ServerTaskStatus::Finished) {
            throw ValidationException::withMessages(['runtime' => "Failed to install {$package} on {$app->server->name}. Check the Server Logs."]);
        }
    }

    private function allocateReverbPort(Application $app): int
    {
        $used = Application::withoutTeamScope()
            ->where('server_id', $app->server_id)
            ->get(['laravel_services'])
            ->map(fn (Application $a) => $a->laravel_services['reverb_port'] ?? null)
            ->filter()
            ->flip();

        for ($port = 8080; $port <= 8199; $port++) {
            if (! $used->has($port)) {
                return $port;
            }
        }

        return 8080;
    }

    /** @param array<string, string> $defaults */
    private function ensureEnvDefaults(Application $app, array $defaults): void
    {
        $env = $app->production();
        foreach ($defaults as $key => $value) {
            $existing = $env->variables()->where('key', $key)->first();
            if ($existing === null) {
                EnvironmentVariable::query()->create([
                    'environment_id' => $env->id,
                    'key' => $key,
                    'value' => $value,
                    'is_secret' => false,
                ]);
            }
        }
    }

    private function ensureReverbEnv(Application $app, int $port): void
    {
        $domain = $app->domains()->orderByDesc('is_primary')->first()->hostname ?? '127.0.0.1';
        $this->ensureEnvDefaults($app, [
            'BROADCAST_CONNECTION' => 'reverb',
            'REVERB_APP_ID' => (string) random_int(100000, 999999),
            'REVERB_APP_KEY' => Str::lower(Str::random(20)),
            'REVERB_APP_SECRET' => Str::lower(Str::random(24)),
            'REVERB_HOST' => $domain,
            'REVERB_PORT' => (string) $port,
            'REVERB_SCHEME' => 'https',
            'REVERB_SERVER_HOST' => '127.0.0.1',
            'REVERB_SERVER_PORT' => (string) $port,
        ]);
    }
}
