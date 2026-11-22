<?php

declare(strict_types=1);

namespace App\Domains\Teams\Repositories;

use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

final class EloquentTeamRepository implements TeamRepository
{
    public function findForUser(User $user, string $ulid): ?Team
    {
        return $user->teams()->where('teams.ulid', $ulid)->first();
    }

    public function personalTeamOf(User $user): Team
    {
        return Team::query()
            ->where('owner_id', $user->id)
            ->where('personal_team', true)
            ->firstOrFail();
    }

    public function ownersOf(Team $team): Collection
    {
        return $team->members()->wherePivot('role', TeamRole::Owner->value)->get();
    }
}
