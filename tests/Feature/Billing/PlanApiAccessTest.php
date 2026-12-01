<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
});

function newToken(User $user): TestResponse
{
    return test()->actingAs($user)->post('/settings/api-tokens', ['name' => 'ci', 'abilities' => ['read'], 'expires_in_days' => 30]);
}

it('refuses API tokens on a plan without API access', function () {
    newToken($this->owner)->assertSessionHasErrors(['plan' => 'API access is on the Starter plan and up. Upgrade to use it.']);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('refuses an API token beyond the plan quota, counting the whole team', function () {
    onPlan($this->team, 'price_starter'); // 3 tokens
    newToken($this->owner)->assertSessionHasNoErrors();
    newToken($this->owner)->assertSessionHasNoErrors();
    // An expired token no longer takes a slot.
    PersonalAccessToken::query()->latest('id')->first()->forceFill(['expires_at' => now()->subDay()])->save();
    newToken($this->owner)->assertSessionHasNoErrors();
    newToken($this->owner)->assertSessionHasNoErrors();

    newToken($this->owner)->assertSessionHasErrors(['plan' => 'Your Starter plan includes 3 API tokens. Upgrade to add more.']);
});

it('keeps existing tokens working after a downgrade', function () {
    $plain = apiToken($this->owner, ['read'], $this->team); // Free: made before the gate, as after a downgrade

    $this->withToken($plain)->getJson('/api/v1/me')->assertOk();
});

it('tells the API tokens page whether the plan allows new tokens', function () {
    $this->actingAs($this->owner)->get('/settings/api-tokens')
        ->assertInertia(fn ($page) => $page->where('apiAccess', false)->where('quota.limit', 0));
});
