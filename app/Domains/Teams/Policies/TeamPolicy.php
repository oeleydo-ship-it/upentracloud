<?php

declare(strict_types=1);

namespace App\Domains\Teams\Policies;

use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Non-members get 404 (not 403) so team existence never leaks.
 * Only owners may touch owners or create new owners.
 */
final class TeamPolicy
{
    public function view(User $user, Team $team): Response
    {
        return $user->belongsToTeam($team) ? Response::allow() : Response::denyAsNotFound();
    }

    public function manageMembers(User $user, Team $team): Response
    {
        $role = $user->roleOn($team);

        if ($role === null) {
            return Response::denyAsNotFound();
        }

        return $role->can(Permission::ManageMembers) ? Response::allow() : Response::deny();
    }

    /** Plan, card and invoices: owners only (spec §4.3). */
    public function manageBilling(User $user, Team $team): Response
    {
        $role = $user->roleOn($team);

        if ($role === null) {
            return Response::denyAsNotFound();
        }

        return $role->can(Permission::ManageBilling) ? Response::allow() : Response::deny();
    }

    public function manageProviders(User $user, Team $team): Response
    {
        $role = $user->roleOn($team);

        if ($role === null) {
            return Response::denyAsNotFound();
        }

        return $role->can(Permission::ManageProviders) ? Response::allow() : Response::deny();
    }

    public function updateMember(User $user, Team $team, User $member, TeamRole $newRole): Response
    {
        $check = $this->manageMembers($user, $team);

        if ($check->denied()) {
            return $check;
        }

        if ($team->personal_team && $member->id === $team->owner_id) {
            return Response::deny('The owner of a personal team always stays its owner.');
        }

        $touchesOwner = $member->roleOn($team) === TeamRole::Owner || $newRole === TeamRole::Owner;

        return $touchesOwner && $user->roleOn($team) !== TeamRole::Owner ? Response::deny() : Response::allow();
    }

    public function removeMember(User $user, Team $team, User $member): Response
    {
        if (! $user->belongsToTeam($team)) {
            return Response::denyAsNotFound();
        }

        if ($team->personal_team && $member->id === $team->owner_id) {
            return Response::deny("You can't leave your personal team.");
        }

        if ($user->is($member)) {
            return Response::allow();
        }

        $check = $this->manageMembers($user, $team);

        if ($check->denied()) {
            return $check;
        }

        return $member->roleOn($team) === TeamRole::Owner && $user->roleOn($team) !== TeamRole::Owner
            ? Response::deny()
            : Response::allow();
    }

    public function delete(User $user, Team $team): Response
    {
        if (! $user->belongsToTeam($team)) {
            return Response::denyAsNotFound();
        }

        return ! $team->personal_team && $user->hasPermission($team, Permission::DeleteTeam)
            ? Response::allow()
            : Response::deny();
    }
}
