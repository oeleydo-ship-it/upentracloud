<?php

declare(strict_types=1);

namespace App\Domains\Teams;

use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Policies\TeamPolicy;
use App\Domains\Teams\Repositories\EloquentTeamRepository;
use App\Domains\Teams\Tenancy\CurrentTeam;

final class TeamsServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        TeamRepository::class => EloquentTeamRepository::class,
        CurrentTeam::class => CurrentTeam::class,
    ];

    protected array $policies = [
        Team::class => TeamPolicy::class,
    ];
}
