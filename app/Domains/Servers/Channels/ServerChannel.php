<?php

declare(strict_types=1);

namespace App\Domains\Servers\Channels;

use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/** `private-servers.{ulid}`: members of the server's team may listen. */
final class ServerChannel
{
    public function join(User $user, string $ulid): bool
    {
        $teamId = Server::withoutTeamScope()->where('ulid', $ulid)->value('team_id');
        $team = is_int($teamId) ? Team::query()->whereKey($teamId)->first() : null;

        return $team instanceof Team && $user->belongsToTeam($team);
    }
}
