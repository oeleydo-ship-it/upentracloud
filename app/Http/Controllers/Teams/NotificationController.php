<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Models\NotificationMute;
use App\Domains\Notifications\Services\NotificationChannels;
use App\Domains\Notifications\Services\WebhookUrl;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
                ->whereIn('type', ['slack', 'discord', 'telegram', 'sms'])
                ->latest('id')
                ->get()
                ->map(fn (NotificationChannel $c): array => [
                    'ulid' => $c->ulid,
                    'type' => $c->type,
                    'label' => $c->config['label'] ?? ($c->type === 'sms' ? 'SMS' : ucfirst($c->type)),
                    // Only the masked number; credentials never leave the server.
                    'detail' => $c->type === 'sms' && isset($c->config['to']) ? self::mask((string) $c->config['to']) : null,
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
            'servers' => Server::withoutTeamScope()->where('team_id', $team->id)->orderBy('name')->get(['id', 'ulid', 'name'])
                ->map(fn (Server $s) => [
                    'ulid' => $s->ulid,
                    'name' => $s->name,
                    'muted' => NotificationMute::withoutTeamScope()->where('user_id', $user->id)->where('server_id', $s->id)->exists(),
                ])->values()->all(),
        ]);
    }

    /** Mute or unmute a server for the signed-in member: no email and no in-app notices about it. */
    public function mute(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('view', $team);
        $data = $request->validate(['server' => ['required', 'string', 'size:26'], 'muted' => ['required', 'boolean']]);
        $server = Server::withoutTeamScope()->where('team_id', $team->id)->where('ulid', $data['server'])->firstOrFail();

        /** @var User $user */
        $user = $request->user();
        if ($data['muted']) {
            NotificationMute::withoutTeamScope()->firstOrCreate(['user_id' => $user->id, 'server_id' => $server->id], ['team_id' => $team->id]);
        } else {
            NotificationMute::withoutTeamScope()->where('user_id', $user->id)->where('server_id', $server->id)->delete();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['muted'] ? "{$server->name} muted for you." : "{$server->name} unmuted."]);

        return back();
    }

    private static function mask(string $number): string
    {
        return strlen($number) > 4 ? str_repeat('•', strlen($number) - 4).substr($number, -4) : $number;
    }

    public function storeWebhook(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);

        $data = $request->validate([
            'type' => ['required', Rule::in(['slack', 'discord', 'telegram', 'sms'])],
            'label' => ['nullable', 'string', 'max:80'],
            'webhook_url' => ['required_if:type,slack,discord', 'nullable', 'url', 'max:255'],
            'bot_token' => ['required_if:type,telegram', 'nullable', 'string', 'max:255'],
            'chat_id' => ['required_if:type,telegram', 'nullable', 'string', 'max:80'],
            'account_sid' => ['required_if:type,sms', 'nullable', 'string', 'regex:/^AC[0-9a-fA-F]{32}$/'],
            'auth_token' => ['required_if:type,sms', 'nullable', 'string', 'max:64'],
            'from' => ['required_if:type,sms', 'nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'to' => ['required_if:type,sms', 'nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::enum(NotificationEvent::class)],
        ]);

        if (in_array($data['type'], ['slack', 'discord'], true)
            && ($problem = WebhookUrl::problem($data['type'], (string) $data['webhook_url'])) !== null) {
            throw ValidationException::withMessages(['webhook_url' => $problem]);
        }

        $config = match ($data['type']) {
            'telegram' => ['label' => $data['label'] ?? 'Telegram', 'bot_token' => $data['bot_token'], 'chat_id' => $data['chat_id']],
            'sms' => ['label' => $data['label'] ?? 'SMS', 'account_sid' => $data['account_sid'], 'auth_token' => $data['auth_token'], 'from' => $data['from'], 'to' => $data['to']],
            default => ['label' => $data['label'] ?? ucfirst($data['type']), 'webhook_url' => $data['webhook_url']],
        };

        $channel = NotificationChannel::withoutTeamScope()->create([
            'team_id' => $team->id,
            'type' => $data['type'],
            'user_id' => null,
            'config' => $config,
        ]);

        foreach (array_unique($data['events']) as $event) {
            $channel->subscriptions()->create(['event' => $event]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => ($data['type'] === 'sms' ? 'SMS' : ucfirst($data['type'])).' channel added.']);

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
