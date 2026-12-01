<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\InviteMember;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\StoreInvitationRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TeamInvitationController extends Controller
{
    public function store(StoreInvitationRequest $request, Team $team, InviteMember $inviteMember): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $inviteMember->handle(
            $team,
            $user,
            $request->string('email')->toString(),
            TeamRole::from($request->string('role')->toString()),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invitation sent.']);

        return back();
    }

    public function resend(Team $team, TeamInvitation $invitation): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);
        abort_unless($invitation->team_id === $team->id, 404);

        $invitation->forceFill(['expires_at' => now()->addDays(7)])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Invitation for {$invitation->email} extended for 7 days."]);

        return back();
    }

    public function destroy(Team $team, TeamInvitation $invitation): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);
        abort_unless($invitation->team_id === $team->id, 404);

        $invitation->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invitation cancelled.']);

        return back();
    }
}
