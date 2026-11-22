<?php

declare(strict_types=1);

namespace App\Domains\Providers;

use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Shared\DomainServiceProvider;

final class ProvidersServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(FakeProvider::class);
        $this->app->singleton(ProviderManager::class);
    }
}
