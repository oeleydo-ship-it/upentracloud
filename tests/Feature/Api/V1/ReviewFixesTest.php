<?php

declare(strict_types=1);

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

test('an operator with a write token may reboot, as on the dashboard', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    // Not ready: past authorization the reboot is a cheap 422 that never reaches a provider.
    $server = Server::factory()->create(['team_id' => $owner->currentTeam->id, 'status' => ServerStatus::Provisioning]);
    $operator = serverMember($server, TeamRole::Operator);

    $this->withToken(apiToken($operator, ['read', 'write']))
        ->postJson("/api/v1/servers/{$server->ulid}/reboot")
        ->assertUnprocessable();
});

test('the databases list skips databases on a deleted server', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $teamId = $user->currentTeam->id;
    $gone = Server::factory()->create(['team_id' => $teamId, 'status' => ServerStatus::Ready]);
    $live = Server::factory()->create(['team_id' => $teamId, 'status' => ServerStatus::Ready]);
    DatabaseInstance::factory()->create(['team_id' => $teamId, 'server_id' => $gone->id, 'name' => 'old']);
    DatabaseInstance::factory()->create(['team_id' => $teamId, 'server_id' => $live->id, 'name' => 'live']);
    $gone->delete();

    $this->withToken(apiToken($user))->getJson('/api/v1/databases')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'live')
        ->assertJsonPath('meta.total', 1);
});
