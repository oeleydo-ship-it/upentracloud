<?php

declare(strict_types=1);

namespace App\Domains\Applications;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Console\RemoveAppLeftovers;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Policies\ApplicationPolicy;
use App\Domains\Shared\DomainServiceProvider;

final class ApplicationsServiceProvider extends DomainServiceProvider
{
    protected array $policies = [
        Application::class => ApplicationPolicy::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->scoped(CreateApplication::class);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([RemoveAppLeftovers::class]);
        }
    }
}
