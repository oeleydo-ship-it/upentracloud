<?php

declare(strict_types=1);

namespace App\Domains\Applications\Policies;

use App\Domains\Applications\Models\Application;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;

/** Apps are team-scoped (another team's app 404s at binding); these decide what a role may do. */
final class ApplicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->can($user, app(CurrentTeam::class)->get(), Permission::ViewResources);
    }

    public function view(User $user, Application $app): bool
    {
        return $this->canAccessApp($user, $app, Permission::ViewResources);
    }

    public function create(User $user): bool
    {
        $team = app(CurrentTeam::class)->get();

        if ($team === null || $user->isRestrictedToAssignedSites($team)) {
            return false;
        }

        return $this->can($user, $team, Permission::ManageApplications);
    }

    public function update(User $user, Application $app): bool
    {
        return $this->canAccessApp($user, $app, Permission::ManageApplications);
    }

    public function deploy(User $user, Application $app): bool
    {
        return $this->canAccessApp($user, $app, Permission::Deploy);
    }

    public function manageDomains(User $user, Application $app): bool
    {
        return $this->canAccessApp($user, $app, Permission::ManageDomains);
    }

    public function delete(User $user, Application $app): bool
    {
        return $this->canAccessApp($user, $app, Permission::ManageApplications);
    }

    /** Env values are shown to anyone who may change the app; others see masked values. */
    public function viewSecrets(User $user, Application $app): bool
    {
        return $this->update($user, $app);
    }

    private function team(Application $app): ?Team
    {
        return Team::query()->whereKey($app->team_id)->first();
    }

    private function canAccessApp(User $user, Application $app, Permission $permission): bool
    {
        $team = $this->team($app);

        return $this->can($user, $team, $permission) && $user->canAccessApplication($app);
    }

    private function can(User $user, ?Team $team, Permission $permission): bool
    {
        return $team !== null && $user->hasPermission($team, $permission);
    }
}
