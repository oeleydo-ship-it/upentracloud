<?php

declare(strict_types=1);

namespace App\Domains\Databases\Policies;

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/**
 * Databases and their users are team-scoped (another team's rows 404 at binding);
 * changing them needs the manage-databases permission. Viewers can only look.
 */
final class DatabasePolicy
{
    public function create(User $user, Server $server): bool
    {
        return $this->can($user, $server->team_id);
    }

    public function update(User $user, DatabaseInstance|DatabaseUser $model): bool
    {
        return $this->can($user, $model->team_id);
    }

    public function delete(User $user, DatabaseInstance|DatabaseUser $model): bool
    {
        return $this->can($user, $model->team_id);
    }

    private function can(User $user, int $teamId): bool
    {
        $team = Team::query()->whereKey($teamId)->first();

        return $team !== null && $user->hasPermission($team, Permission::ManageDatabases);
    }
}
