<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\IpRestriction;
use App\Models\User;

// These tests send real bearer tokens. Sanctum::actingAs would set the user before the
// api group middleware runs and hide the ordering bugs they guard against.

test('bearer token lists the token team servers', function () {
    $user = User::factory()->withPersonalTeam()->create();
    Server::factory()->create(['team_id' => $user->currentTeam->id, 'status' => ServerStatus::Ready]);
    $plain = $user->createToken('cli', ['read'])->plainTextToken;

    $this->withToken($plain)
        ->getJson('/api/v1/servers')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('bearer token is blocked outside the team ip allowlist', function () {
    $user = User::factory()->withPersonalTeam()->create();
    IpRestriction::withoutTeamScope()->create([
        'team_id' => $user->currentTeam->id,
        'ip_or_cidr' => '203.0.113.0/24',
    ]);
    $plain = $user->createToken('cli', ['read'])->plainTextToken;

    $this->withToken($plain)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->getJson('/api/v1/servers')
        ->assertForbidden()
        ->assertJsonPath('message', "Your IP address is not on this team's allowlist.");

    $this->withToken($plain)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->getJson('/api/v1/servers')
        ->assertOk();
});
