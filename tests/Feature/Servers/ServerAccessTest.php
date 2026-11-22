<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

it("returns 404 for another team's server", function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $bobs = Server::factory()->create(['team_id' => $bob->current_team_id]);

    $this->actingAs($alice)->get("/servers/{$bobs->ulid}")->assertNotFound();
    $this->actingAs($alice)->post("/servers/{$bobs->ulid}/connect")->assertNotFound();
});

it('lists only the current team servers', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    Server::factory()->create(['team_id' => $alice->current_team_id, 'name' => 'alice-web']);
    Server::factory()->create(['team_id' => $bob->current_team_id, 'name' => 'bob-web']);

    $this->actingAs($alice)->get('/servers')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('servers/index')
        ->has('servers', 1)
        ->where('servers.0.name', 'alice-web'));
});

it('lets viewers see a server but not change it', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $viewer = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $owner->current_team_id])->save();
    $server = Server::factory()->byo()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($viewer)->get("/servers/{$server->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page->component('servers/show')->where('can.manage', false));
    $this->actingAs($viewer)->post("/servers/{$server->ulid}/connect")->assertForbidden();
});

it('never sends secrets to the browser', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);
    $server->forceFill(['agent_token_hash' => str_repeat('a', 64), 'host_key_fingerprint' => 'SHA256:zzz'])->save();
    SshKey::query()->create([
        'server_id' => $server->id, 'public_key' => 'ssh-ed25519 AAAA x', 'private_key' => 'PRIVATE-KEY-MATERIAL', 'fingerprint' => 'SHA256:x',
    ]);

    $html = $this->actingAs($owner)->get("/servers/{$server->ulid}")->assertOk()->getContent();

    expect($html)->not->toContain('PRIVATE-KEY-MATERIAL')
        ->not->toContain(str_repeat('a', 64))
        ->not->toContain('agent_token_hash')
        ->not->toContain('byo_token_hash');
});
