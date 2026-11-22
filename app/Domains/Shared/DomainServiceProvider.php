<?php

declare(strict_types=1);

namespace App\Domains\Shared;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Base provider for a domain module. Subclasses declare their container
 * bindings and model policies; both are registered automatically.
 */
abstract class DomainServiceProvider extends ServiceProvider
{
    /**
     * Interface => implementation, bound as scoped (one instance per request or job).
     *
     * @var array<class-string, class-string>
     */
    protected array $scopedBindings = [];

    /**
     * Model => policy.
     *
     * @var array<class-string, class-string>
     */
    protected array $policies = [];

    public function register(): void
    {
        foreach ($this->scopedBindings as $abstract => $concrete) {
            $this->app->scoped($abstract, $concrete);
        }
    }

    public function boot(): void
    {
        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }
    }
}
