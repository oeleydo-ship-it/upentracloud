<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Teams\Actions\AcceptInvitation;
use App\Domains\Teams\Models\TeamInvitation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AcceptInvitationController extends Controller
{
    public function show(Request $request, TeamInvitation $invitation): Response
    {
        return Inertia::render('teams/accept-invitation', [
            'invitation' => [
                'ulid' => $invitation->ulid,
                'teamName' => $invitation->team->name,
                'role' => $invitation->role->label(),
                'email' => $invitation->email,
                'expired' => $invitation->isExpired(),
            ],
            'token' => $request->string('token')->toString(),
        ]);
    }

    public function store(Request $request, TeamInvitation $invitation, AcceptInvitation $acceptInvitation): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();
        $team = $acceptInvitation->handle($invitation, $user, $validated['token']);

        Inertia::flash('toast', ['type' => 'success', 'message' => "You joined {$team->name}."]);

        return to_route('dashboard');
    }
}
