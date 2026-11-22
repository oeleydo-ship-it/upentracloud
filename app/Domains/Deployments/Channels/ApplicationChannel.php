<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Channels;

use App\Domains\Applications\Models\Application;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/** `private-apps.{ulid}`: members of the app's team may listen to its deployments. */
final class ApplicationChannel
{
    public function join(User $user, string $ulid): bool
    {
        $teamId = Application::withoutTeamScope()->where('ulid', $ulid)->value('team_id');
        $team = is_int($teamId) ? Team::query()->whereKey($teamId)->first() : null;

        return $team instanceof Team && $user->belongsToTeam($team);
    }
}
