<?php

declare(strict_types=1);

namespace App\Domains\Servers\Policies;

use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Servers are team-scoped, so another team's server already 404s at route binding;
 * these checks decide what a member's role allows.
 */
final class ServerPolicy
{
    public function viewAny(User $user): bool
    {
        $team = app(CurrentTeam::class)->get();

        return $team !== null && $user->hasPermission($team, Permission::ViewResources);
    }

    public function view(User $user, Server $server): Response
    {
        $team = $this->teamOf($server);

        return $team !== null && $user->hasPermission($team, Permission::ViewResources)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        $team = app(CurrentTeam::class)->get();

        return $team !== null && $user->hasPermission($team, Permission::ManageServers);
    }

    public function manage(User $user, Server $server): bool
    {
        $team = $this->teamOf($server);

        return $team !== null && $user->hasPermission($team, Permission::ManageServers);
    }

    /** Run-time actions (reboot, power, restart services/workers, alerts, scans): managers and operators. */
    public function operate(User $user, Server $server): bool
    {
        $team = $this->teamOf($server);

        return $team !== null && ($user->hasPermission($team, Permission::ManageServers)
            || $user->hasPermission($team, Permission::OperateServers));
    }

    private function teamOf(Server $server): ?Team
    {
        return Team::query()->whereKey($server->team_id)->first();
    }
}
