<?php

declare(strict_types=1);

namespace App\Domains\SourceControl;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\SourceControl\Actions\RegisterGitHubHooks;

final class SourceControlServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->afterResolving(CreateApplication::class, function (CreateApplication $create): void {
            $create->afterCreate($this->app->make(RegisterGitHubHooks::class));
        });
    }
}
