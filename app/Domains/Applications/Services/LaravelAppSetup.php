<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\InstallLaravelServiceOnLive;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Scheduling\Actions\DeleteWorker;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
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
            'install' => '"$PHP_BIN" artisan telescope:install --no-interaction || true; "$PHP_BIN" artisan migrate --force || true',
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
            'install' => '"$PHP_BIN" artisan install:api --no-interaction || true',
        ],
        'laravel/octane' => [
            'name' => 'Laravel Octane',
            'description' => 'High-performance application server (FrankenPHP / Swoole).',
            'install' => '',
        ],
        'spatie/laravel-permission' => [
            'name' => 'Spatie Permission',
            'description' => 'Role and permission management for Laravel.',
            'install' => '"$PHP_BIN" artisan vendor:publish --provider="Spatie\\\\Permission\\\\PermissionServiceProvider" --no-interaction || true; "$PHP_BIN" artisan migrate --force || true',
        ],
    ];

    public function __construct(
        private readonly DeleteWorker $deleteWorker,
        private readonly SyncWorkers $syncWorkers,
        private readonly TaskRunner $tasks,
        private readonly AuditLogger $audit,
        private readonly SiteRefresher $sites,
        private readonly ScriptRenderer $scripts,
        private readonly SshService $ssh,
        private readonly EnvRenderer $env,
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
            // Composer and optimize take minutes: longer than a web request may wait.
            $this->startOnLive($app, 'service', $service, $by);

            return 'Installing '.ucfirst($service)." on {$app->server->name}. This takes a few minutes; the status here updates when it's done.";
        }

        $this->removeWorker($app, $service, $by);
        self::clearError($app, $service);
        if ($service !== 'queue') {
            // Drops the /horizon location and its htpasswd file, or Reverb's proxy.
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

        $this->startOnLive($app, 'plugin', $package, $by);

        return "Installing {$package} on {$app->server->name}. This takes a few minutes; the status here updates when it's done.";
    }

    /**
     * The slow part of enabling a service on a live release, run by InstallLaravelServiceOnLive.
     *
     * @throws ValidationException
     */
    public function installServiceOnLive(Application $app, string $service, ?User $by = null): void
    {
        if (($app->laravel_services[$service] ?? false) !== true) {
            return; // Turned off again while this waited on the queue.
        }

        // The .env goes up first: Horizon needs QUEUE_CONNECTION=redis, Reverb its REVERB_* keys.
        $this->runOnLive($app, ucfirst($service)." on {$app->name}", match ($service) {
            'horizon' => 'laravel/horizon',
            'reverb' => 'laravel/reverb',
            default => null,
        }, $service === 'horizon' ? AppDashboards::installScript('horizon') : '', [$service], $by, pushEnv: true);

        if ($service !== 'queue') {
            // The /horizon login, or Reverb's websocket proxy.
            $this->refreshSite($app);
        }

        $this->ensureWorker($app, $service, $by);
        $this->audit->record('app.laravel_service_enabled', $app, ['service' => $service]);
    }

    /**
     * The slow part of installing a plugin on a live release, run by InstallLaravelServiceOnLive.
     *
     * @throws ValidationException
     */
    public function installPluginOnLive(Application $app, string $package, ?User $by = null): void
    {
        $postInstall = self::PLUGINS[$package]['install'] ?? '';
        if ($package === 'laravel/pulse') {
            $postInstall = trim($postInstall."\n".AppDashboards::installScript('pulse'));
        }
        $this->runOnLive($app, "Install {$package} on {$app->name}", $package, $postInstall, [], $by);
        if ($package === 'laravel/pulse') {
            $this->refreshSite($app);
        }
        $this->audit->record('app.laravel_plugin_installed', $app, ['package' => $package]);
    }

    /** Whether an install of $target (a service or package) is queued or running. */
    public static function pending(Application $app, string $target): bool
    {
        return Cache::has(self::cacheKey($app, $target, 'pending'));
    }

    /** Why the last install of $target failed, if it did. */
    public static function lastError(Application $app, string $target): ?string
    {
        $error = Cache::get(self::cacheKey($app, $target, 'error'));

        return is_string($error) ? $error : null;
    }

    public static function recordError(Application $app, string $target, string $message): void
    {
        Cache::put(self::cacheKey($app, $target, 'error'), $message, now()->addDay());
    }

    public static function clearError(Application $app, string $target): void
    {
        Cache::forget(self::cacheKey($app, $target, 'error'));
    }

    public static function finishPending(Application $app, string $target): void
    {
        Cache::forget(self::cacheKey($app, $target, 'pending'));
    }

    private static function cacheKey(Application $app, string $target, string $what): string
    {
        return "laravel-install:{$app->id}:{$target}:{$what}";
    }

    /**
     * @param  'service'|'plugin'  $kind
     */
    private function startOnLive(Application $app, string $kind, string $target, ?User $by): void
    {
        // Longer than the job may wait for a deploy's lock plus its own run.
        Cache::put(self::cacheKey($app, $target, 'pending'), true, now()->addMinutes(90));
        self::clearError($app, $target);
        $this->audit->record('app.laravel_install_started', $app, ['kind' => $kind, 'target' => $target]);

        InstallLaravelServiceOnLive::dispatch($app->id, $kind, $target, $by?->id);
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
            if (($services[$service] ?? false) === true) {
                $changed = $this->ensureWorkerRecord($app, $service) || $changed;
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
        $this->runOnLive($app, "Protect {$label} on {$app->name}", null, AppDashboards::installScript($name), [], $by);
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

    public function commandFor(string $service, Application $app): string
    {
        $php = PhpVersionManager::binaryFor($app->phpVersion());
        $reverbPort = (int) ($app->laravel_services['reverb_port'] ?? 8080);

        return match ($service) {
            'queue' => "{$php} artisan queue:work --sleep=3 --tries=3 --max-time=3600",
            'horizon' => "{$php} artisan horizon",
            'reverb' => "{$php} artisan reverb:start --host=127.0.0.1 --port={$reverbPort}",
            default => throw new \InvalidArgumentException("Unknown service {$service}"),
        };
    }

    /** The app's Supervisor worker that runs $service, if any. */
    public function workerFor(Application $app, string $service): ?Worker
    {
        $workers = Worker::withoutTeamScope()
            ->where('application_id', $app->id)
            ->where('command', 'like', $this->workerPattern($service))
            ->orderBy('id')
            ->get();

        // Upentra's own command (whatever PHP binary it started with) before one the user wrote.
        return $workers->first(fn (Worker $w) => self::withoutPhp($w->command) === self::withoutPhp($this->commandFor($service, $app)))
            ?? $workers->first();
    }

    private function workerPattern(string $service): string
    {
        return match ($service) {
            'queue' => '%artisan queue:work%',
            'horizon' => '%artisan horizon',
            'reverb' => '%artisan reverb:start%',
            default => throw new \InvalidArgumentException("Unknown service {$service}"),
        };
    }

    private static function withoutPhp(string $command): string
    {
        return (string) preg_replace('/^php(\d+(\.\d+)?)?\s+/', '', $command);
    }

    /**
     * Makes sure the service has a worker that runs it with the app's PHP version. A worker the
     * user wrote themselves (other queue options) is kept as it is.
     *
     * @return bool whether a worker was created or changed
     */
    private function ensureWorkerRecord(Application $app, string $service): bool
    {
        $command = $this->commandFor($service, $app);
        $worker = $this->workerFor($app, $service);

        if ($worker !== null) {
            if ($worker->command === $command || self::withoutPhp($worker->command) !== self::withoutPhp($command)) {
                return false;
            }

            // Started with another PHP version, e.g. before the app's version changed.
            $worker->forceFill(['command' => $command])->save();

            return true;
        }

        $worker = new Worker(['team_id' => $app->team_id, 'server_id' => $app->server_id]);
        $worker->fill([
            'application_id' => $app->id,
            'command' => $command,
            'directory' => $app->path().'/current',
            'processes' => 1,
        ])->save();
        $this->audit->record('worker.created', $worker, ['command' => $command, 'processes' => 1]);

        return true;
    }

    /** @throws ValidationException when Supervisor could not be updated */
    private function ensureWorker(Application $app, string $service, ?User $by): void
    {
        $this->ensureWorkerRecord($app, $service);

        if (! $this->syncWorkers->handle($app->server, $by)) {
            throw ValidationException::withMessages(['runtime' => ucfirst($service)." is installed, but Supervisor on {$app->server->name} was not updated. Check the Server Logs."]);
        }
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

    /**
     * Runs a change in the live release the way a deploy does: as upentra, with the app's PHP
     * version, then caches config and routes again. Run as root, Composer skips its scripts, so
     * package:discover never ran and a new package's routes (like /horizon) stayed unregistered.
     *
     * Files an earlier root run left in the release or storage are handed back to upentra first,
     * and with $pushEnv the app's current environment is written to shared/.env.
     *
     * @param  list<string>  $restart  services whose processes restart on the new code (queue, horizon, reverb)
     *
     * @throws ValidationException
     */
    private function runOnLive(Application $app, string $title, ?string $package, string $postInstall, array $restart, ?User $by, bool $pushEnv = false): void
    {
        $appPath = $app->path();
        $root = [
            'set -euo pipefail',
            'release=$(readlink -f '.Shell::quote($appPath.'/current').')',
        ];

        try {
            if ($pushEnv) {
                $upload = '/root/.upentra/uploads/'.Str::lower((string) Str::ulid()).'.env';
                $this->ssh->execute($app->server, 'install -d -m 700 /root/.upentra/uploads');
                $this->ssh->upload($app->server, $this->env->render($app), $upload);
                $root[] = 'install -o upentra -g upentra -m 600 '.Shell::quote($upload).' '.Shell::quote($appPath.'/shared/.env');
                $root[] = 'rm -f '.Shell::quote($upload);
            }

            $root[] = 'find "$release" '.Shell::quote($appPath.'/shared/storage').' -xdev -user root -exec chown -h upentra {} + 2>/dev/null || true';

            $script = implode("\n", $root)."\n".$this->scripts->renderAsUser('deploy.laravel-service-live', [
                'current' => $appPath.'/current',
                'phpBin' => PhpVersionManager::binaryFor($app->phpVersion()),
                'package' => $package,
                'postInstall' => $postInstall,
                'restart' => $restart,
            ]);

            $task = $this->tasks->run($app->server, $title, $script, $by, 600);
        } catch (SshException $e) {
            throw ValidationException::withMessages(['runtime' => $e->getMessage()]);
        }

        if ($task->status !== ServerTaskStatus::Finished) {
            $what = $package ?? 'the change';
            throw ValidationException::withMessages(['runtime' => "Failed to install {$what} on {$app->server->name}. Check the Server Logs."]);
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

    /**
     * Reverb listens on 127.0.0.1:$port (REVERB_SERVER_*); browsers and the app's broadcaster
     * reach it through nginx on the app's hostname over 443 (REVERB_HOST/PORT/SCHEME). The
     * VITE_ copies are what Laravel Echo is built with.
     */
    private function ensureReverbEnv(Application $app, int $port): void
    {
        $domain = $app->domains()->orderByDesc('is_primary')->first()->hostname ?? SiteConfig::internalHostname($app);
        $this->ensureEnvDefaults($app, [
            'BROADCAST_CONNECTION' => 'reverb',
            'REVERB_APP_ID' => (string) random_int(100000, 999999),
            'REVERB_APP_KEY' => Str::lower(Str::random(20)),
            'REVERB_APP_SECRET' => Str::lower(Str::random(24)),
            'REVERB_HOST' => $domain,
            'REVERB_PORT' => '443',
            'REVERB_SCHEME' => 'https',
            'REVERB_SERVER_HOST' => '127.0.0.1',
            'REVERB_SERVER_PORT' => (string) $port,
        ]);

        $env = $app->production();
        // Earlier versions pointed REVERB_PORT at the local port, which nothing outside the server can reach.
        $publicPort = $env->variables()->where('key', 'REVERB_PORT')->first();
        if ($publicPort !== null && $publicPort->value === (string) $port) {
            $publicPort->forceFill(['value' => '443'])->save();
        }

        /** @var array<string, string> $values */
        $values = $env->variables()->pluck('value', 'key')->all();
        $this->ensureEnvDefaults($app, [
            'VITE_REVERB_APP_KEY' => (string) ($values['REVERB_APP_KEY'] ?? ''),
            'VITE_REVERB_HOST' => (string) ($values['REVERB_HOST'] ?? $domain),
            'VITE_REVERB_PORT' => (string) ($values['REVERB_PORT'] ?? '443'),
            'VITE_REVERB_SCHEME' => (string) ($values['REVERB_SCHEME'] ?? 'https'),
        ]);
    }
}
