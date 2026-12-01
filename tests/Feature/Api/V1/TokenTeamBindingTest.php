<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\PersonalAccessToken;

/** A user whose personal team is A, who is also an Admin on team B. */
function userInTwoTeams(): array
{
    $user = User::factory()->withPersonalTeam()->create();
    $teamA = $user->currentTeam;
    onBusinessPlan($teamA); // creating tokens needs API access
    $teamB = Team::factory()->create(['name' => 'Team B']);
    $teamB->members()->attach($user, ['role' => TeamRole::Admin->value]);

    return [$user, $teamA, $teamB];
}

test('token keeps acting on the team it was created for after the user switches team', function () {
    [$user, $teamA, $teamB] = userInTwoTeams();
    $serverA = Server::factory()->create(['team_id' => $teamA->id, 'status' => ServerStatus::Ready]);
    Server::factory()->create(['team_id' => $teamB->id, 'status' => ServerStatus::Ready]);

    $this->actingAs($user)->post('/settings/api-tokens', ['name' => 'ci', 'abilities' => ['read']])
        ->assertSessionHasNoErrors();
    $token = PersonalAccessToken::query()->sole();
    expect($token->team_id)->toBe($teamA->id);

    // The plain text is only flashed once; give the settings-made token a known secret instead.
    $secret = str_repeat('a', 40);
    $token->forceFill(['token' => hash('sha256', $secret)])->save();
    $user->forceFill(['current_team_id' => $teamB->id])->save();

    $this->withToken("{$token->id}|{$secret}")
        ->getJson('/api/v1/servers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $serverA->ulid);
});

test('token is refused after its user leaves the token team', function () {
    [$user, , $teamB] = userInTwoTeams();
    $plain = apiToken($user, ['read'], $teamB);
    $teamB->members()->detach($user);

    $this->withToken($plain)
        ->getJson('/api/v1/servers')
        ->assertForbidden()
        ->assertExactJson(['message' => 'This token is not valid for any of your teams.']);
});

test('legacy token without a team is refused', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $plain = $user->createToken('legacy', ['read'])->plainTextToken;

    $this->withToken($plain)
        ->getJson('/api/v1/servers')
        ->assertForbidden()
        ->assertExactJson(['message' => 'This token is not valid for any of your teams.']);
});

test('api tokens page shows each token team', function () {
    [$user, $teamA] = userInTwoTeams();
    apiToken($user, ['read'], $teamA);

    $this->actingAs($user)->get('/settings/api-tokens')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/api-tokens')
            ->where('tokens.0.team', $teamA->name));
});
