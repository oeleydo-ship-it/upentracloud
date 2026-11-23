<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Services\NotificationChannels;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Each member chooses their own email notices; owners and admins can see everyone's. */
class NotificationController extends Controller
{
    public function show(Request $request, Team $team, NotificationChannels $channels): Response
    {
        Gate::authorize('view', $team);

        /** @var User $user */
        $user = $request->user();

        $members = null;
        if (Gate::allows('manageMembers', $team)) {
            $byUser = NotificationChannel::withoutTeamScope()->with('subscriptions')->where('team_id', $team->id)->get()->keyBy('user_id');
            $members = $team->members()->orderBy('team_members.id')->get()->map(fn (User $member) => [
                'name' => $member->name,
                'email' => $member->email,
                'events' => ($channel = $byUser->get($member->id)) instanceof NotificationChannel ? NotificationChannels::values($channel) : [],
            ])->values()->all();
        }

        return Inertia::render('teams/notifications', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'events' => array_map(fn (NotificationEvent $e) => ['value' => $e->value, 'label' => $e->label()], NotificationEvent::cases()),
            'mine' => $channels->eventsFor($team, $user),
            'members' => $members,
        ]);
    }

    public function update(Request $request, Team $team, NotificationChannels $channels): RedirectResponse
    {
        Gate::authorize('view', $team);
        $data = $request->validate([
            'events' => ['present', 'array'],
            'events.*' => [Rule::enum(NotificationEvent::class)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $channels->update($team, $user, array_values(array_map(fn (string $e) => NotificationEvent::from($e), $data['events'])));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Notification settings saved.']);

        return back();
    }
}
