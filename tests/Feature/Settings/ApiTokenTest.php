<?php

declare(strict_types=1);

use App\Domains\Audit\Models\SecurityEvent;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\PersonalAccessToken;

it('creates a token, shows it once and logs a security event', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->actingAs($user)
        ->followingRedirects()
        ->post('/settings/api-tokens', ['name' => 'CI deploys', 'abilities' => ['read', 'deploy']])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/api-tokens')
            ->hasFlash('plainToken')
            ->has('tokens', 1)
            ->where('tokens.0.name', 'CI deploys')
            ->missing('tokens.0.token'));

    $token = PersonalAccessToken::query()->sole();
    expect($token->abilities)->toBe(['read', 'deploy'])
        ->and(SecurityEvent::query()->where('type', 'api_token.created')->where('user_id', $user->id)->exists())->toBeTrue();

    $this->actingAs($user)->get('/settings/api-tokens')
        ->assertInertia(fn (AssertableInertia $page) => $page->missingFlash('plainToken'));
});

it('rejects unknown abilities', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->actingAs($user)->post('/settings/api-tokens', ['name' => 'x', 'abilities' => ['admin']])
        ->assertSessionHasErrors('abilities.0');

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('requires at least one ability and a name', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access

    $this->actingAs($user)->post('/settings/api-tokens', ['name' => '', 'abilities' => []])
        ->assertSessionHasErrors(['name', 'abilities']);
});

it('revokes a token and logs it', function () {
    $user = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($user->currentTeam); // creating tokens needs API access
    $token = $user->createToken('old', ['read'])->accessToken;

    $this->actingAs($user)->delete("/settings/api-tokens/{$token->id}")->assertRedirect();

    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(SecurityEvent::query()->where('type', 'api_token.revoked')->exists())->toBeTrue();
});

it("cannot revoke someone else's token", function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $token = $owner->createToken('theirs', ['read'])->accessToken;
    $intruder = User::factory()->withPersonalTeam()->create();

    $this->actingAs($intruder)->delete("/settings/api-tokens/{$token->id}")->assertNotFound();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});
