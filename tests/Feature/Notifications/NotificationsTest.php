<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Notifications\CertificateExpiring;
use App\Domains\Notifications\Notifications\DeploymentFinished;
use App\Domains\Notifications\Notifications\ServerOffline;
use App\Domains\Notifications\Notifications\ServerOnline;
use App\Domains\Notifications\Notifications\ServerSuspended;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Actions\AcceptInvitation;
use App\Domains\Teams\Actions\InviteMember;
use App\Domains\Teams\Actions\RemoveMember;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Mail\TeamInvitationMail;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = onBusinessPlan(Team::query()->findOrFail($this->owner->current_team_id));
});

function subscribedEvents(Team $team, User $user): array
{
    $channel = NotificationChannel::withoutTeamScope()->where('team_id', $team->id)->where('user_id', $user->id)->first();

    return $channel === null ? [] : $channel->subscriptions()->pluck('event')->map->value->sort()->values()->all();
}

function joinTeam(Team $team, User $owner, TeamRole $role = TeamRole::Developer): User
{
    $member = User::factory()->withPersonalTeam()->create();
    $invitation = app(InviteMember::class)->handle($team, $owner, $member->email, $role);
    $token = null;
    Mail::assertQueued(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($member, &$token) {
        $token = $mail->plainToken;

        return $mail->hasTo($member->email);
    });
    app(AcceptInvitation::class)->handle($invitation, $member, (string) $token);

    return $member;
}

it('subscribes the owner of a new team and each new member to the default events', function () {
    $member = joinTeam($this->team, $this->owner);
    $defaults = collect(NotificationEvent::defaults())->map->value->sort()->values()->all();

    expect(subscribedEvents($this->team, $this->owner))->toBe($defaults)
        ->and(subscribedEvents($this->team, $member))->toBe($defaults)
        ->and($defaults)->not->toContain('deployment.completed');
});

it('mails only current team members subscribed to the event', function () {
    $member = joinTeam($this->team, $this->owner);
    $removed = joinTeam($this->team, $this->owner);
    app(RemoveMember::class)->handle($this->team, $removed);
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);

    app(Notifier::class)->send($this->team, NotificationEvent::ServerOffline, $server);

    Notification::assertSentTo([$this->owner, $member], ServerOffline::class);
    Notification::assertNotSentTo($removed, ServerOffline::class);
    expect(NotificationChannel::withoutTeamScope()->where('user_id', $removed->id)->where('team_id', $this->team->id)->exists())->toBeFalse();
});

it('skips a channel whose user left the team even if the channel remains', function () {
    $stranger = User::factory()->create();
    $channel = NotificationChannel::query()->create(['team_id' => $this->team->id, 'type' => 'email', 'user_id' => $stranger->id]);
    $channel->subscriptions()->create(['event' => NotificationEvent::ServerOffline]);

    app(Notifier::class)->send($this->team, NotificationEvent::ServerOffline, Server::factory()->ready()->create(['team_id' => $this->team->id]));

    Notification::assertNotSentTo($stranger, ServerOffline::class);
    Notification::assertSentTo($this->owner, ServerOffline::class);
});

it('lets each member change only their own subscriptions', function () {
    $member = joinTeam($this->team, $this->owner);

    $this->actingAs($member)->put("/teams/{$this->team->ulid}/notifications", ['events' => ['deployment.completed', 'server.offline']])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(subscribedEvents($this->team, $member))->toBe(['deployment.completed', 'server.offline'])
        ->and(subscribedEvents($this->team, $this->owner))->toBe(collect(NotificationEvent::defaults())->map->value->sort()->values()->all());

    $this->actingAs($member)->put("/teams/{$this->team->ulid}/notifications", ['events' => ['not.an.event']])->assertSessionHasErrors('events.0');
    $this->actingAs(User::factory()->withPersonalTeam()->create())->put("/teams/{$this->team->ulid}/notifications", ['events' => []])->assertNotFound();
});

it('shows a member their own settings and owners everyone', function () {
    $member = joinTeam($this->team, $this->owner);

    $this->actingAs($member)->get("/teams/{$this->team->ulid}/notifications")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('teams/notifications')
        ->where('mine', collect(NotificationEvent::defaults())->map->value->values()->all())
        ->where('members', null)
        ->has('events', count(NotificationEvent::cases())));

    $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/notifications")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('members', 2)
        ->where('members.1.email', $member->email));
});

it('mails a failed deployment with its reason and never output or environment values', function () {
    $ssh = FakeSshService::install();
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id, 'name' => 'shop']);
    EnvironmentVariable::query()->create(['environment_id' => $app->production()->id, 'key' => 'APP_KEY', 'value' => 'base64:TOP-SECRET-VALUE']);
    $ssh->respondTo('/git clone/', new CommandResult(128, "fatal: repository not found TOP-SECRET-OUTPUT\n", false));

    app(QueueDeployment::class)->handle($app->fresh(), 'manual');

    Notification::assertSentTo($this->owner, DeploymentFinished::class, function (DeploymentFinished $n) use ($app) {
        $mail = $n->toMail($this->owner);
        $text = json_encode($mail->toArray());

        return $mail->subject === 'Deploy of shop failed'
            && str_contains($text, (string) $app->deployments()->value('failure_reason'))
            && str_contains($text, $this->team->name)
            && ! str_contains($text, 'TOP-SECRET-OUTPUT')
            && ! str_contains($text, 'TOP-SECRET-VALUE')
            && $mail->actionUrl === route('apps.deployments.show', [$app->ulid, $app->deployments()->value('ulid')]);
    });
    Notification::assertSentTimes(DeploymentFinished::class, 1);
});

it('mails successful deployments only to those who asked for them', function () {
    FakeSshService::install();
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id, 'name' => 'shop']);
    $fan = joinTeam($this->team, $this->owner);
    $this->actingAs($fan)->put("/teams/{$this->team->ulid}/notifications", ['events' => ['deployment.completed']]);

    app(QueueDeployment::class)->handle($app->fresh(), 'manual');

    Notification::assertSentTo($fan, DeploymentFinished::class, fn (DeploymentFinished $n) => $n->toMail($fan)->subject === 'shop deployed');
    Notification::assertNotSentTo($this->owner, DeploymentFinished::class);
});

it('mails when a server goes offline and when it comes back', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);

    ServerWentOffline::dispatch($server->id);
    ServerCameOnline::dispatch($server->id);

    Notification::assertSentTo($this->owner, ServerOffline::class, fn (ServerOffline $n) => $n->toMail($this->owner)->subject === 'web-1 is offline'
        && $n->toMail($this->owner)->actionUrl === route('servers.show', $server->ulid));
    Notification::assertSentTo($this->owner, ServerOnline::class, fn (ServerOnline $n) => $n->toMail($this->owner)->subject === 'web-1 is back online');
});

it('warns once per certificate 14 days before it expires and again after renewal', function () {
    Date::setTestNow('2026-11-23 06:00:00');
    $ssh = FakeSshService::install();
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id]);
    $domain = Domain::query()->create(['team_id' => $this->team->id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom', 'certificate_status' => 'issued']);
    $certbot = fn (string $date) => $ssh->clearResponses()->respondTo('/certbot certificates/', new CommandResult(0, "  Certificate Name: shop.example.com\n    Expiry Date: {$date} (VALID: 10 days)\n", false));

    $certbot('2026-12-03 10:00:00+00:00');
    $this->artisan('certificates:check')->assertSuccessful();
    $this->artisan('certificates:check')->assertSuccessful();

    Notification::assertSentToTimes($this->owner, CertificateExpiring::class, 1);
    Notification::assertSentTo($this->owner, CertificateExpiring::class, fn (CertificateExpiring $n) => $n->toMail($this->owner)->subject === 'The certificate for shop.example.com expires in 10 days');
    expect($domain->fresh()->expiry_notified_at)->not->toBeNull();

    $certbot('2027-03-01 10:00:00+00:00'); // renewed
    $this->artisan('certificates:check')->assertSuccessful();
    expect($domain->fresh()->expiry_notified_at)->toBeNull();

    Date::setTestNow('2027-02-20 06:00:00');
    $this->artisan('certificates:check')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, CertificateExpiring::class, 2);
});

it('defines the suspended server notice for billing', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);

    app(Notifier::class)->send($this->team, NotificationEvent::ServerSuspended, $server);

    Notification::assertSentTo($this->owner, ServerSuspended::class, fn (ServerSuspended $n) => $n->toMail($this->owner)->subject === 'web-1 was suspended');
});

it('queues notifications on the notifications queue', function () {
    $notification = new ServerOffline('web-1', 'Acme', 'https://example.test/servers/x');

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->queue)->toBe('notifications');
});
