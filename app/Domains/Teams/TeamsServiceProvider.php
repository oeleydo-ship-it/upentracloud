<?php

declare(strict_types=1);

namespace App\Domains\Teams;

use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Repositories\EloquentTeamRepository;

final class TeamsServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        TeamRepository::class => EloquentTeamRepository::class,
    ];
}
