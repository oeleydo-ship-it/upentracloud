<?php

declare(strict_types=1);

use App\Domains\Audit\Models\SecurityEvent;
use App\Models\User;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;

it('records failed logins as security events without the password', function () {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'ada@example.com']);

    $this->post('/login', ['email' => 'ada@example.com', 'password' => 'wrong-password']);

    $event = SecurityEvent::query()->where('type', 'login.failed')->sole();
    expect($event->user_id)->toBe($user->id)
        ->and($event->meta)->toBe(['email' => 'ada@example.com'])
        ->and(json_encode($event->toArray()))->not->toContain('wrong-password');
});

it('records failed logins for unknown emails without a user', function () {
    $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'whatever']);

    expect(SecurityEvent::query()->where('type', 'login.failed')->sole()->user_id)->toBeNull();
});

it('records successful logins', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    expect(SecurityEvent::query()->where('type', 'login.succeeded')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('records two-factor changes', function () {
    $user = User::factory()->withPersonalTeam()->create();

    event(new TwoFactorAuthenticationEnabled($user));
    event(new TwoFactorAuthenticationDisabled($user));

    expect(SecurityEvent::query()->where('user_id', $user->id)->orderBy('id')->pluck('type')->all())
        ->toBe(['two_factor.enabled', 'two_factor.disabled']);
});
