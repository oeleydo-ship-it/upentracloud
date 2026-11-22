<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Teams\Models\Team;
use App\Models\User;

/**
 * Returns the team a signed-in user acts for, repairing a stale or missing
 * current team by falling back to (or creating) their personal team.
 */
final class ResolveUserTeam
{
    public function __construct(private readonly CreatePersonalTeam $createPersonalTeam) {}

    public function handle(User $user): Team
    {
        $current = $user->currentTeam;

        if ($current !== null && $user->belongsToTeam($current)) {
            return $current;
        }

        $personal = Team::query()
            ->where('owner_id', $user->id)
            ->where('personal_team', true)
            ->first();

        if ($personal === null) {
            return $this->createPersonalTeam->handle($user);
        }

        $user->forceFill(['current_team_id' => $personal->id])->save();
        $user->setRelation('currentTeam', $personal);

        return $personal;
    }
}
