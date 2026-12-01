<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;

test('reads are limited per token', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $first = apiToken($user);
    $second = apiToken($user);

    // Free plan budget (api_requests_per_minute = 60); bigger plans: PlanRateLimitTest.
    for ($i = 0; $i < 60; $i++) {
        $this->withToken($first)->getJson('/api/v1/templates')->assertOk();
    }

    $this->withToken($first)->getJson('/api/v1/templates')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('message', 'Too Many Attempts.');

    // The limit belongs to the token, not the user or the IP. The test client reuses
    // one app, so drop the guard's cached user or it would keep the first token.
    $this->app['auth']->forgetGuards();
    $this->withToken($second)->getJson('/api/v1/templates')->assertOk();
});

test('writes have a tighter limit', function () {
    $user = User::factory()->withPersonalTeam()->create();
    // Not ready, so each reboot is a cheap 422 that never reaches SSH or a provider.
    $server = Server::factory()->create(['team_id' => $user->currentTeam->id, 'status' => ServerStatus::Provisioning]);
    $plain = apiToken($user, ['read', 'write']);

    for ($i = 0; $i < 10; $i++) {
        $this->withToken($plain)->postJson("/api/v1/servers/{$server->ulid}/reboot")->assertUnprocessable();
    }

    $this->withToken($plain)->postJson("/api/v1/servers/{$server->ulid}/reboot")
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    // Reads on the same token still have their own budget.
    $this->withToken($plain)->getJson('/api/v1/templates')->assertOk();
});
