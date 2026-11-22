<?php

declare(strict_types=1);

namespace App\Domains\Platform;

use App\Domains\Platform\Console\MakeSuperAdminCommand;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Shared\DomainServiceProvider;

final class PlatformServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        PlatformSettings::class => PlatformSettings::class,
    ];

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([MakeSuperAdminCommand::class]);
        }
    }
}
