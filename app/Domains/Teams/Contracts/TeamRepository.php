<?php

declare(strict_types=1);

namespace App\Domains\Teams\Contracts;

use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

interface TeamRepository
{
    /** A team the user belongs to, by public ULID; null when absent or not a member. */
    public function findForUser(User $user, string $ulid): ?Team;

    public function personalTeamOf(User $user): Team;

    /** @return Collection<int, User> */
    public function ownersOf(Team $team): Collection;
}
