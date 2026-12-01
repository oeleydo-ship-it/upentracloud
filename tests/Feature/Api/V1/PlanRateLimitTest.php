<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->user->current_team_id);
});

it('takes the per-minute API budget from the token team plan', function () {
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter', 'api_requests_per_minute' => 3]);
    onPlan($this->team, 'price_starter');
    $plain = apiToken($this->user, ['read'], $this->team);

    foreach (range(1, 3) as $_) {
        $this->withToken($plain)->getJson('/api/v1/me')->assertOk()->assertHeader('X-RateLimit-Limit', '3');
    }

    $this->withToken($plain)->getJson('/api/v1/me')->assertStatus(429);
});

it('gives a bigger plan a bigger budget', function () {
    onBusinessPlan($this->team);

    $this->withToken(apiToken($this->user, ['read'], $this->team))->getJson('/api/v1/me')
        ->assertOk()->assertHeader('X-RateLimit-Limit', '300');
});
