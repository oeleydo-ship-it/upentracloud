<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\ChangeMemberRole;
use App\Domains\Teams\Actions\RemoveMember;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    public function update(Request $request, Team $team, User $member, ChangeMemberRole $changeMemberRole): RedirectResponse
    {
        Gate::authorize('view', $team);
        abort_unless($member->belongsToTeam($team), 404);

        $validated = $request->validate(['role' => ['required', Rule::enum(TeamRole::class)]]);
        $role = TeamRole::from($validated['role']);

        Gate::authorize('updateMember', [$team, $member, $role]);

        $changeMemberRole->handle($team, $member, $role);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Role updated.']);

        return back();
    }

    public function destroy(Request $request, Team $team, User $member, RemoveMember $removeMember): RedirectResponse
    {
        Gate::authorize('view', $team);
        abort_unless($member->belongsToTeam($team), 404);
        Gate::authorize('removeMember', [$team, $member]);

        $removeMember->handle($team, $member);

        if ($member->is($request->user())) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "You left {$team->name}."]);

            return to_route('dashboard');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Member removed.']);

        return back();
    }
}
