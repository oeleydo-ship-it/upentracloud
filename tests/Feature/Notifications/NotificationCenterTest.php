<?php

declare(strict_types=1);

use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Jobs\PruneInbox;
use App\Domains\Notifications\Models\InboxNotice;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Models\NotificationMute;
use App\Domains\Notifications\Notifications\BackupFailedNotice;
use App\Domains\Notifications\Notifications\ServerOffline;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();
    Http::fake();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);
    $this->viewer = serverMember($this->server, TeamRole::Viewer);
});

it('puts every event in each member\'s inbox with a severity and link', function () {
    ServerWentOffline::dispatch($this->server->id);

    $notices = InboxNotice::withoutTeamScope()->orderBy('user_id')->get();
    expect($notices)->toHaveCount(2)
        ->and($notices->pluck('user_id')->all())->toBe([$this->owner->id, $this->viewer->id])
        ->and($notices[0]->severity)->toBe('critical')
        ->and($notices[0]->title)->toBe('web-1 is offline')
        ->and($notices[0]->url)->toBe("/servers/{$this->server->ulid}");
});

it('lets a member mute a server: no email and no in-app notice about it for them', function () {
    $this->actingAs($this->owner)->post(route('teams.notifications.mutes', $this->team->ulid), ['server' => $this->server->ulid, 'muted' => true])
        ->assertRedirect();
    expect(NotificationMute::withoutTeamScope()->count())->toBe(1);

    ServerWentOffline::dispatch($this->server->id);

    Notification::assertNotSentTo($this->owner, ServerOffline::class);
    expect(InboxNotice::withoutTeamScope()->where('user_id', $this->owner->id)->count())->toBe(0)
        ->and(InboxNotice::withoutTeamScope()->where('user_id', $this->viewer->id)->count())->toBe(1);

    $this->actingAs($this->owner)->post(route('teams.notifications.mutes', $this->team->ulid), ['server' => $this->server->ulid, 'muted' => false]);
    expect(NotificationMute::withoutTeamScope()->count())->toBe(0);

    $other = Server::factory()->ready()->create();
    $this->actingAs($this->owner)->post(route('teams.notifications.mutes', $this->team->ulid), ['server' => $other->ulid, 'muted' => true])->assertNotFound();
});

it('shows the inbox and the bell summary for the current project only, and marks notices read', function () {
    ServerWentOffline::dispatch($this->server->id);
    $otherTeamUser = User::factory()->withPersonalTeam()->create();
    InboxNotice::withoutTeamScope()->create([
        'team_id' => $otherTeamUser->current_team_id, 'user_id' => $this->owner->id, 'event' => 'server.offline',
        'severity' => 'critical', 'title' => 'elsewhere',
    ]);

    $this->actingAs($this->owner)->getJson(route('inbox.summary'))->assertOk()
        ->assertJsonPath('unread', 1)->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', 'web-1 is offline');

    $this->actingAs($this->owner)->get(route('inbox.index', ['show' => 'unread', 'severity' => 'critical']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('notifications/index')->has('notices.data', 1)->where('unread', 1));

    $ulid = InboxNotice::withoutTeamScope()->where('user_id', $this->owner->id)->where('team_id', $this->team->id)->value('ulid');
    $this->actingAs($this->viewer)->postJson(route('inbox.read'), ['ids' => [$ulid]])->assertOk();
    expect(InboxNotice::withoutTeamScope()->where('ulid', $ulid)->value('read_at'))->toBeNull(); // not theirs

    $this->actingAs($this->owner)->postJson(route('inbox.read'), ['all' => true])->assertOk();
    $this->actingAs($this->owner)->getJson(route('inbox.summary'))->assertJsonPath('unread', 0);
    expect(InboxNotice::withoutTeamScope()->where('title', 'elsewhere')->value('read_at'))->toBeNull(); // other project untouched
});

it('adds an SMS channel and texts it through Twilio for subscribed events', function () {
    onBusinessPlan($this->team);
    $sid = 'AC'.str_repeat('a', 32);

    $this->actingAs($this->owner)->post(route('teams.notifications.webhooks.store', $this->team->ulid), [
        'type' => 'sms', 'account_sid' => $sid, 'auth_token' => 'secret-token', 'from' => '+15005550006', 'to' => 'not-a-number',
        'events' => ['server.offline'],
    ])->assertSessionHasErrors('to');

    $this->actingAs($this->owner)->post(route('teams.notifications.webhooks.store', $this->team->ulid), [
        'type' => 'sms', 'account_sid' => $sid, 'auth_token' => 'secret-token', 'from' => '+15005550006', 'to' => '+971501234567',
        'events' => ['server.offline'],
    ])->assertSessionHasNoErrors();

    $channel = NotificationChannel::withoutTeamScope()->where('type', 'sms')->sole();
    expect($channel->getRawOriginal('config'))->not->toContain('secret-token'); // stored encrypted

    $this->actingAs($this->owner)->get(route('teams.notifications.show', $this->team->ulid))
        ->assertInertia(fn (Assert $page) => $page->where('webhooks.0.type', 'sms')->where('webhooks.0.detail', str_repeat('•', 9).'4567'));

    ServerWentOffline::dispatch($this->server->id);

    Http::assertSent(fn (HttpRequest $r) => $r->url() === "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json"
        && $r['To'] === '+971501234567' && str_contains($r['Body'], 'web-1'));
});

it('notifies when a backup fails', function () {
    $destination = BackupDestination::withoutTeamScope()->create([
        'team_id' => $this->team->id, 'name' => 'S3', 'driver' => 's3', 'bucket' => 'b', 'credentials' => ['access_key' => 'a', 'secret_key' => 'b'],
    ]);
    $backup = Backup::withoutTeamScope()->create([
        'team_id' => $this->team->id, 'backup_destination_id' => $destination->id, 'server_id' => $this->server->id,
        'kind' => 'files', 'status' => 'failed', 'failure_reason' => 'Verification failed: the uploaded object was not found in the bucket.',
    ]);

    app(Notifier::class)->send($this->team, NotificationEvent::BackupFailed, $backup);

    Notification::assertSentTo($this->owner, BackupFailedNotice::class, fn (BackupFailedNotice $n) => $n->target === 'server files' && str_contains((string) $n->reason, 'not found'));
    expect(InboxNotice::withoutTeamScope()->where('event', 'backup.failed')->first())
        ->severity->toBe('critical')
        ->title->toBe('Backup of server files on web-1 failed');
});

it('prunes read notices after 90 days and all after 180', function () {
    $make = fn (string $at, ?string $read) => InboxNotice::withoutTeamScope()->create([
        'team_id' => $this->team->id, 'user_id' => $this->owner->id, 'event' => 'x', 'severity' => 'info', 'title' => $at,
        'created_at' => $at, 'read_at' => $read,
    ]);
    Date::setTestNow('2026-12-01');
    $make('2026-08-01', '2026-08-02'); // read, 122 days → gone
    $make('2026-08-01', null);         // unread, 122 days → kept
    $make('2026-05-01', null);         // 214 days → gone
    $make('2026-11-30', '2026-11-30'); // recent → kept

    (new PruneInbox)->handle();

    expect(InboxNotice::withoutTeamScope()->orderBy('id')->pluck('title')->all())->toBe(['2026-08-01', '2026-11-30']);
});
