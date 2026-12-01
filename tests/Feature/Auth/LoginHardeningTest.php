<?php

declare(strict_types=1);

use App\Domains\Audit\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

function seedSession(string $id, ?int $userId): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '10.0.0.1',
        'user_agent' => 'test',
        'payload' => base64_encode(serialize([])),
        'last_activity' => time(),
    ]);
}

it('checks a password hash even when the email is unknown, so timing does not reveal accounts', function () {
    $hash = Hash::partialMock();
    $hash->shouldReceive('make')->zeroOrMoreTimes()->andReturn('$2y$04$dummydummydummydummydu');
    $hash->shouldReceive('check')->once()->andReturnFalse();

    $this->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'whatever'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('sends security headers on web pages', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeaderMissing('X-Powered-By');
});

it('keeps sign-in pages out of shared caches', function () {
    $response = $this->get(route('login'));

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('throttles registration attempts per IP', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('register.store'), ['name' => 'x', 'email' => "bad-{$i}", 'password' => 'p']);
    }

    $this->post(route('register.store'), ['name' => 'x', 'email' => 'bad', 'password' => 'p'])
        ->assertTooManyRequests();
});

it('throttles password reset link requests', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('password.email'), ['email' => 'someone@example.com']);
    }

    $this->post(route('password.email'), ['email' => 'someone@example.com'])->assertTooManyRequests();
});

it('answers a reset link request for an unknown email the same way as for a known one', function () {
    $known = User::factory()->create();

    $unknownResponse = $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => 'nobody@example.com']);
    $knownResponse = $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => $known->email]);

    $unknownResponse->assertSessionHasNoErrors()->assertRedirect(route('password.request'));
    $knownResponse->assertSessionHasNoErrors()->assertRedirect(route('password.request'));
    expect($unknownResponse->getSession()->get('status'))->toBe($knownResponse->getSession()->get('status'));
});

it('throttles password reset submissions', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('password.update'), ['token' => 'bad', 'email' => 'a@b.test', 'password' => 'x', 'password_confirmation' => 'x']);
    }

    $this->post(route('password.update'), ['token' => 'bad', 'email' => 'a@b.test', 'password' => 'x', 'password_confirmation' => 'x'])
        ->assertTooManyRequests();
});

it('signs out other sessions and records an event when the password changes', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    seedSession('other-device-session-of-user-0001', $user->id);
    seedSession('session-of-a-different-user-0001', $other->id);
    $oldRememberToken = $user->getRememberToken();

    $this->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', 'other-device-session-of-user-0001')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'session-of-a-different-user-0001')->exists())->toBeTrue()
        ->and($user->fresh()->getRememberToken())->not->toBe($oldRememberToken)
        ->and(SecurityEvent::query()->where('type', 'password.changed')->where('user_id', $user->id)->exists())->toBeTrue();

    $this->assertAuthenticatedAs($user);
});

it('signs out every session when the password is reset', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    seedSession('stolen-session-of-the-user-00001', $user->id);
    $token = Password::createToken($user);

    $this->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ])->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
});

it('lets a user sign out their other browser sessions', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    seedSession('forgotten-laptop-session-000001', $user->id);

    $this->actingAs($user)
        ->from(route('security.edit'))
        ->delete(route('other-sessions.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', 'forgotten-laptop-session-000001')->exists())->toBeFalse()
        ->and(SecurityEvent::query()->where('type', 'sessions.revoked')->exists())->toBeTrue();
});

it('requires the current password to sign out other sessions', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    seedSession('forgotten-laptop-session-000002', $user->id);

    $this->actingAs($user)
        ->from(route('security.edit'))
        ->delete(route('other-sessions.destroy'), ['password' => 'wrong'])
        ->assertSessionHasErrors('password');

    expect(DB::table('sessions')->where('id', 'forgotten-laptop-session-000002')->exists())->toBeTrue();
});

it('lists the user\'s sessions on the security page without exposing session ids', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    seedSession('another-device-session-id-00001', $user->id);
    seedSession('someone-elses-session-id-000001', User::factory()->create()->id);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn ($page) => $page
            ->component('settings/security')
            ->has('sessions', 1)
            ->where('sessions.0.id', hash('sha256', 'another-device-session-id-00001'))
            ->where('sessions.0.is_current', false)
            ->where('sessions.0.ip_address', '10.0.0.1'));
});
