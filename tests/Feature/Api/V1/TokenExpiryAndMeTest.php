<?php

declare(strict_types=1);

use App\Models\PersonalAccessToken;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/** Creates a token through the settings page and returns it with a known plain text. */
function settingsToken(User $user, array $payload): array
{
    test()->actingAs($user)
        ->post('/settings/api-tokens', ['name' => 'ci', 'abilities' => ['read'], ...$payload])
        ->assertSessionHasNoErrors();

    $token = PersonalAccessToken::query()->latest('id')->firstOrFail();
    $secret = str_repeat('b', 40);
    $token->forceFill(['token' => hash('sha256', $secret)])->save();

    return [$token, "{$token->id}|{$secret}"];
}

test('expired token is a 401', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access
    [$token, $plain] = settingsToken($user, ['expires_in_days' => 30]);

    expect($token->expires_at?->toDateString())->toBe(now()->addDays(30)->toDateString());

    app('auth')->forgetGuards();
    $this->withToken($plain)->getJson('/api/v1/me')->assertOk();

    $this->travel(31)->days();
    app('auth')->forgetGuards();

    $this->withToken($plain)->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Unauthenticated.');
});

test('token without an expiry never expires', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access
    [$token, $plain] = settingsToken($user, ['expires_in_days' => null]);

    expect($token->expires_at)->toBeNull();

    $this->travel(400)->days();
    app('auth')->forgetGuards();

    $this->withToken($plain)->getJson('/api/v1/me')->assertOk();
});

test('token expiry must be an allowed value', function (mixed $days) {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->actingAs($user)
        ->post('/settings/api-tokens', ['name' => 'ci', 'abilities' => ['read'], 'expires_in_days' => $days])
        ->assertSessionHasErrors('expires_in_days');

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([7, 0, -30, 'ninety', 3650]);

test('api tokens page shows each token expiry', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access
    settingsToken($user, ['expires_in_days' => 90]);

    $this->actingAs($user)->get('/settings/api-tokens')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tokens.0.expiresAt', fn (?string $value) => $value !== null
                && str_starts_with($value, now()->addDays(90)->toDateString())));
});

test('me returns only safe fields', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access
    $team = $user->currentTeam;
    $plain = apiToken($user, ['read', 'deploy']);

    $this->withToken($plain)->getJson('/api/v1/me')
        ->assertOk()
        ->assertExactJsonStructure(['data' => [
            'name', 'email', 'team' => ['ulid', 'name'], 'abilities', 'tokenExpiresAt',
        ]])
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.team.ulid', $team->ulid)
        ->assertJsonPath('data.abilities', ['read', 'deploy'])
        ->assertJsonPath('data.tokenExpiresAt', null);
});

test('me needs the read ability', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->withToken(apiToken($user, ['deploy']))->getJson('/api/v1/me')->assertForbidden();
});

test('the old user endpoint is gone', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->withToken(apiToken($user))->getJson('/api/user')->assertNotFound();
});
