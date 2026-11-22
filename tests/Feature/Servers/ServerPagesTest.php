<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

it('shows where setup stopped and why', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->create([
        'team_id' => $owner->current_team_id,
        'status' => ServerStatus::Failed,
    ]);
    $server->forceFill(['failed_step' => 'run-provisioning-script', 'failure_reason' => 'The provisioning script stopped with exit code 100.'])->save();

    $this->actingAs($owner)->get("/servers/{$server->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('servers/show')
        ->where('server.failureReason', 'The provisioning script stopped with exit code 100.')
        ->where('steps.0.state', 'done')
        ->where('steps.2.state', 'done')
        ->where('steps.3.key', 'run-provisioning-script')
        ->where('steps.3.state', 'failed')
        ->where('steps.4.state', 'pending')
        ->where('can.manage', true));
});

it('marks the running step while the server is connecting', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->byo()->create(['team_id' => $owner->current_team_id, 'status' => ServerStatus::Connecting]);

    $this->actingAs($owner)->get("/servers/{$server->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('steps.0.key', 'wait-for-ssh')
        ->where('steps.0.state', 'running')
        ->where('steps.1.state', 'pending'));
});

it('shows every step done once the server is ready', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->get("/servers/{$server->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('steps', fn ($steps) => collect($steps)->every(fn ($s) => $s['state'] === 'done')));
});
