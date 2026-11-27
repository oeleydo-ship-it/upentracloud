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

        $webhooks = Gate::allows('manageMembers', $team)
            ? NotificationChannel::withoutTeamScope()
                ->with('subscriptions')
                ->where('team_id', $team->id)
                ->whereIn('type', ['slack', 'discord', 'telegram'])
                ->latest('id')
                ->get()
                ->map(fn (NotificationChannel $c): array => [
                    'ulid' => $c->ulid,
                    'type' => $c->type,
                    'label' => $c->config['label'] ?? ucfirst($c->type),
                    'events' => NotificationChannels::values($c),
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('teams/notifications', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'events' => array_map(fn (NotificationEvent $e) => ['value' => $e->value, 'label' => $e->label()], NotificationEvent::cases()),
            'mine' => $channels->eventsFor($team, $user),
            'members' => $members,
            'webhooks' => $webhooks,
            'canManage' => Gate::allows('manageMembers', $team),
        ]);
    }

    public function storeWebhook(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);

        $data = $request->validate([
            'type' => ['required', Rule::in(['slack', 'discord', 'telegram'])],
            'label' => ['nullable', 'string', 'max:80'],
            'webhook_url' => ['required_if:type,slack,discord', 'nullable', 'url', 'max:255'],
            'bot_token' => ['required_if:type,telegram', 'nullable', 'string', 'max:255'],
            'chat_id' => ['required_if:type,telegram', 'nullable', 'string', 'max:80'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::enum(NotificationEvent::class)],
        ]);

        $config = $data['type'] === 'telegram'
            ? ['label' => $data['label'] ?? 'Telegram', 'bot_token' => $data['bot_token'], 'chat_id' => $data['chat_id']]
            : ['label' => $data['label'] ?? ucfirst($data['type']), 'webhook_url' => $data['webhook_url']];

        $channel = NotificationChannel::withoutTeamScope()->create([
            'team_id' => $team->id,
            'type' => $data['type'],
            'user_id' => null,
            'config' => $config,
        ]);

        foreach (array_unique($data['events']) as $event) {
            $channel->subscriptions()->create(['event' => $event]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => ucfirst($data['type']).' channel added.']);

        return back();
    }

    public function destroyWebhook(Team $team, NotificationChannel $channel): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);
        abort_unless($channel->team_id === $team->id && $channel->type !== 'email', 404);

        $channel->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Notification channel removed.']);

        return back();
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
