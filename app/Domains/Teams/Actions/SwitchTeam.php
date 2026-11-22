<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class SwitchTeam
{
    /**
     * @throws AuthorizationException when the user is not a member of the team
     */
    public function handle(User $user, Team $team): void
    {
        if (! $user->belongsToTeam($team)) {
            throw new AuthorizationException('You are not a member of this team.');
        }

        $user->forceFill(['current_team_id' => $team->id])->save();
    }
}
