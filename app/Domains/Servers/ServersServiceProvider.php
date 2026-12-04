<?php

declare(strict_types=1);

namespace App\Domains\Servers;

use App\Domains\Servers\Console\RepairNginx;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Policies\ServerPolicy;
use App\Domains\Servers\Terminal\TerminalMailbox;
use App\Domains\Shared\DomainServiceProvider;

final class ServersServiceProvider extends DomainServiceProvider
{
    protected array $policies = [
        Server::class => ServerPolicy::class,
    ];

    public function register(): void
    {
        parent::register();

        // One mailbox per process: in tests the browser side and the worker share it in memory.
        $this->app->singleton(TerminalMailbox::class, fn ($app) => new TerminalMailbox(inMemory: $app->runningUnitTests()));
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([RepairNginx::class]);
        }
    }
}
