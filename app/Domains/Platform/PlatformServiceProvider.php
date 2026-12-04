<?php

declare(strict_types=1);

namespace App\Domains\Platform;

use App\Domains\Platform\Console\MakeSuperAdminCommand;
use App\Domains\Platform\Console\ReencryptSecretsCommand;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Install\InstallerEnvironment;
use App\Domains\Platform\Install\InstallState;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Shared\DomainServiceProvider;
use Throwable;

final class PlatformServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        PlatformSettings::class => PlatformSettings::class,
        InstallState::class => InstallState::class,
    ];

    public function register(): void
    {
        parent::register();

        // Fresh upload without .env: let the installer run on files (see InstallerEnvironment).
        if (! $this->app->runningInConsole()) {
            InstallerEnvironment::apply($this->app);
        }
    }

    public function boot(): void
    {
        parent::boot();

        $this->applyAppName();

        if ($this->app->runningInConsole()) {
            $this->commands([MakeSuperAdminCommand::class, ReencryptSecretsCommand::class]);
        }
    }

    /** The app name chosen in the setup wizard (or admin settings) wins over APP_NAME. */
    private function applyAppName(): void
    {
        if ($this->app->runningUnitTests() || (bool) config('install.needs_environment')) {
            return;
        }

        try {
            $name = $this->app->make(PlatformSettings::class)->get(PlatformSettingKey::AppName);
        } catch (Throwable) {
            return; // No database or cache yet (fresh install).
        }

        if (is_string($name) && $name !== '') {
            config(['app.name' => $name]);
        }
    }
}
