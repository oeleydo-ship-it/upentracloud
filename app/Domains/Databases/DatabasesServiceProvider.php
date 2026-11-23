<?php

declare(strict_types=1);

namespace App\Domains\Databases;

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Policies\DatabasePolicy;
use App\Domains\Shared\DomainServiceProvider;

final class DatabasesServiceProvider extends DomainServiceProvider
{
    protected array $policies = [
        DatabaseInstance::class => DatabasePolicy::class,
        DatabaseUser::class => DatabasePolicy::class,
    ];
}
