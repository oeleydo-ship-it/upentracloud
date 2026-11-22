<?php

declare(strict_types=1);

namespace App\Domains\Servers;

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Policies\ServerPolicy;
use App\Domains\Shared\DomainServiceProvider;

final class ServersServiceProvider extends DomainServiceProvider
{
    protected array $policies = [
        Server::class => ServerPolicy::class,
    ];
}
