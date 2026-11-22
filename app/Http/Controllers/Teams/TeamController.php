<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\CreateTeam;
use App\Domains\Teams\Actions\DeleteTeam;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\StoreTeamRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('teams/create');
    }

    public function store(StoreTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $team = $createTeam->handle($user, $request->string('name')->trim()->toString());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Team {$team->name} created."]);

        return to_route('dashboard');
    }

    public function show(Request $request, Team $team): Response
    {
        Gate::authorize('view', $team);

        /** @var User $user */
        $user = $request->user();

        $members = $team->members()->orderBy('team_members.id')->get()->map(fn (User $member): array => [
            'ulid' => $member->ulid,
            'name' => $member->name,
            'email' => $member->email,
            'role' => $member->membership->getAttribute('role')?->value,
            'isYou' => $member->is($user),
        ])->values()->all();

        $canManage = Gate::allows('manageMembers', $team);

        $invitations = $canManage
            ? TeamInvitation::query()->where('team_id', $team->id)->latest()->get()
                ->map(fn (TeamInvitation $invitation): array => [
                    'ulid' => $invitation->ulid,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'expiresAt' => $invitation->expires_at->toIso8601String(),
                    'expired' => $invitation->isExpired(),
                ])->values()->all()
            : [];

        return Inertia::render('teams/settings', [
            'team' => [
                'ulid' => $team->ulid,
                'name' => $team->name,
                'personal' => $team->personal_team,
            ],
            'members' => $members,
            'invitations' => $invitations,
            'roles' => array_map(fn (TeamRole $role) => $role->value, TeamRole::assignable()),
            'can' => [
                'manageMembers' => $canManage,
                'deleteTeam' => Gate::allows('delete', $team),
                'makeOwners' => $user->roleOn($team) === TeamRole::Owner,
            ],
        ]);
    }

    public function destroy(Team $team, DeleteTeam $deleteTeam): RedirectResponse
    {
        Gate::authorize('delete', $team);

        $deleteTeam->handle($team);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Team {$team->name} deleted."]);

        return to_route('dashboard');
    }
}
