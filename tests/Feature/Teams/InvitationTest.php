<?php

declare(strict_types=1);

use App\Domains\Teams\Actions\AcceptInvitation;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Mail\TeamInvitationMail;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** @return array{0: Team, 1: User} */
function teamWithAdmin(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $team = onBusinessPlan(Team::factory()->for($owner, 'owner')->create(['name' => 'Acme']));
    $admin = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($admin->id, ['role' => TeamRole::Admin->value]);

    return [$team, $admin];
}

/** Invite through the HTTP endpoint and capture the plain token from the sent mail. */
function inviteViaHttp(TestCase $test, Team $team, User $by, string $email, string $role = 'developer'): string
{
    $test->actingAs($by)
        ->post("/teams/{$team->ulid}/invitations", ['email' => $email, 'role' => $role])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $token = null;
    Mail::assertQueued(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($email, &$token) {
        $token = $mail->plainToken;

        return $mail->hasTo($email);
    });

    return (string) $token;
}

beforeEach(fn () => Mail::fake());

it('lets an admin invite a developer and the invitee accept', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'dev@example.com');
    $invitation = TeamInvitation::query()->where('email', 'dev@example.com')->firstOrFail();

    expect($invitation->token_hash)->not->toBe($token);

    $dev = User::factory()->withPersonalTeam()->create(['email' => 'dev@example.com']);
    $this->actingAs($dev)->post("/invitations/{$invitation->ulid}/accept", ['token' => $token])->assertRedirect();

    expect($dev->roleOn($team))->toBe(TeamRole::Developer)
        ->and($dev->fresh()->current_team_id)->toBe($team->id)
        ->and(TeamInvitation::query()->count())->toBe(0);
});

it('uses the invitation subject copy', function () {
    [$team, $admin] = teamWithAdmin();
    inviteViaHttp($this, $team, $admin, 'dev@example.com');

    Mail::assertQueued(
        TeamInvitationMail::class,
        fn (TeamInvitationMail $mail) => $mail->envelope()->subject === "You're invited to join Acme on Upentra",
    );
});

it('forbids developers from inviting', function () {
    [$team] = teamWithAdmin();
    $dev = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);

    $this->actingAs($dev)->post("/teams/{$team->ulid}/invitations", ['email' => 'x@example.com', 'role' => 'viewer'])
        ->assertForbidden();
    Mail::assertNothingQueued();
});

it('hides teams from non-members', function () {
    [$team] = teamWithAdmin();
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($stranger)->post("/teams/{$team->ulid}/invitations", ['email' => 'x@example.com', 'role' => 'viewer'])
        ->assertNotFound();
});

it('cannot invite as owner or invite an existing member', function () {
    [$team, $admin] = teamWithAdmin();

    $this->actingAs($admin)->post("/teams/{$team->ulid}/invitations", ['email' => 'x@example.com', 'role' => 'owner'])
        ->assertSessionHasErrors('role');
    $this->actingAs($admin)->post("/teams/{$team->ulid}/invitations", ['email' => $admin->email, 'role' => 'viewer'])
        ->assertSessionHasErrors('email');
});

it('rejects acceptance by a different signed-in email', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $other = User::factory()->withPersonalTeam()->create(['email' => 'y@example.com']);

    $this->actingAs($other)
        ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->post("/invitations/{$invitation->ulid}/accept", ['token' => $token])
        ->assertRedirect()
        ->assertSessionHasErrors(['token' => 'This invitation was sent to x@example.com. Sign in with that email to accept it.']);

    expect($other->roleOn($team))->toBeNull();
});

it('rejects a wrong token', function () {
    [$team, $admin] = teamWithAdmin();
    inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $invitee = User::factory()->withPersonalTeam()->create(['email' => 'x@example.com']);

    $this->actingAs($invitee)->post("/invitations/{$invitation->ulid}/accept", ['token' => str_repeat('a', 40)])
        ->assertSessionHasErrors(['token' => 'This invitation link is not valid. Ask a team admin to send a new one.']);
});

it('rejects expired invitations', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $invitee = User::factory()->withPersonalTeam()->create(['email' => 'x@example.com']);

    $this->travel(8)->days();

    $this->actingAs($invitee)->post("/invitations/{$invitation->ulid}/accept", ['token' => $token])
        ->assertSessionHasErrors(['token' => 'This invitation has expired. Ask a team admin to send a new one.']);

    expect($invitee->roleOn($team))->toBeNull();
});

it('lets an admin cancel a pending invitation', function () {
    [$team, $admin] = teamWithAdmin();
    inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();

    $this->actingAs($admin)->delete("/teams/{$team->ulid}/invitations/{$invitation->ulid}")->assertRedirect();

    expect(TeamInvitation::query()->count())->toBe(0);
});

it('renders the invitation email with a link to accept', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();

    $html = (new TeamInvitationMail($invitation, $token))->render();

    expect($html)->toContain('Accept invitation')
        ->toContain(route('invitations.show', ['invitation' => $invitation->ulid, 'token' => $token], false));
});

it('warns on the invitation page when the signed-in email does not match', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $other = User::factory()->withPersonalTeam()->create(['email' => 'y@example.com']);

    $this->actingAs($other)->get("/invitations/{$invitation->ulid}?token={$token}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('teams/accept-invitation')
            ->where('problem', 'This invitation was sent to x@example.com. Sign in with that email to accept it.'));
});

it('locks the invitation while accepting so a double click cannot fail', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'dev@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $dev = User::factory()->withPersonalTeam()->create(['email' => 'dev@example.com']);

    $locked = [];
    DB::listen(function ($query) use (&$locked) {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'from `team_invitations`') && str_contains($sql, 'for update')) {
            $locked[] = $sql;
        }
    });

    app(AcceptInvitation::class)->handle($invitation, $dev, $token);

    expect($locked)->not->toBeEmpty();
});

it('skips a queued invitation email whose token was replaced by a re-invite', function () {
    [$team] = teamWithAdmin();
    $invitation = TeamInvitation::query()->create([
        'team_id' => $team->id,
        'email' => 'x@example.com',
        'role' => TeamRole::Developer,
        'token_hash' => TeamInvitation::hashToken('first'),
        'expires_at' => now()->addDays(7),
    ]);
    $stale = (new TeamInvitationMail($invitation, 'first'))->to('x@example.com');
    // A re-invite rotates the token; the queued job re-loads the invitation with the new hash.
    $invitation->forceFill(['token_hash' => TeamInvitation::hashToken('second')])->save();
    $fresh = (new TeamInvitationMail($invitation->fresh(), 'second'))->to('x@example.com');

    // A real mail manager on the array transport (Mail::fake() in beforeEach would only record a queue push).
    config(['mail.default' => 'array']);
    $manager = new MailManager(app());

    $stale->send($manager);
    $fresh->send($manager);

    $sent = $manager->mailer('array')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and($sent->first()->toString())->toContain('token=3Dsecond');
});

it('drops a queued invitation email when the invitation was cancelled', function () {
    expect((new ReflectionClass(TeamInvitationMail::class))->getProperty('deleteWhenMissingModels')->getDefaultValue())
        ->toBeTrue();
});

it('rate limits invitations so the platform cannot be used to mass-mail', function () {
    [$team, $admin] = teamWithAdmin();

    foreach (range(1, 20) as $i) {
        $this->actingAs($admin)->post("/teams/{$team->ulid}/invitations", ['email' => "p{$i}@example.com", 'role' => 'viewer']);
    }

    $this->actingAs($admin)->post("/teams/{$team->ulid}/invitations", ['email' => 'p21@example.com', 'role' => 'viewer'])
        ->assertStatus(429);
});
