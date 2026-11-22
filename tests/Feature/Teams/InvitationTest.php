<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Mail\TeamInvitationMail;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** @return array{0: Team, 1: User} */
function teamWithAdmin(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::factory()->for($owner, 'owner')->create(['name' => 'Acme']);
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

    $this->actingAs($other)->post("/invitations/{$invitation->ulid}/accept", ['token' => $token])
        ->assertForbidden()
        ->assertSee('This invitation was sent to x@example.com. Sign in with that email to accept it.');

    expect($other->roleOn($team))->toBeNull();
});

it('rejects a wrong token', function () {
    [$team, $admin] = teamWithAdmin();
    inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $invitee = User::factory()->withPersonalTeam()->create(['email' => 'x@example.com']);

    $this->actingAs($invitee)->post("/invitations/{$invitation->ulid}/accept", ['token' => str_repeat('a', 40)])
        ->assertForbidden();
});

it('rejects expired invitations', function () {
    [$team, $admin] = teamWithAdmin();
    $token = inviteViaHttp($this, $team, $admin, 'x@example.com');
    $invitation = TeamInvitation::query()->firstOrFail();
    $invitee = User::factory()->withPersonalTeam()->create(['email' => 'x@example.com']);

    $this->travel(8)->days();

    $this->actingAs($invitee)->post("/invitations/{$invitation->ulid}/accept", ['token' => $token])
        ->assertStatus(410);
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
