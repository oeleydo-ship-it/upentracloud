<?php

declare(strict_types=1);

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

it('shows every plan quota and feature, and the team usage of each', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::query()->findOrFail($owner->current_team_id);
    $server = Server::factory()->ready()->create(['team_id' => $team->id]);
    DatabaseInstance::factory()->create(['server_id' => $server->id, 'team_id' => $team->id]);

    $this->actingAs($owner)->get("/teams/{$team->ulid}/billing")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.2.slug', 'pro')
            ->where('plans.2.limits.databases', 50)
            ->where('plans.2.limits.backupRetentionDays', 30)
            ->where('plans.2.limits.apiRequestsPerMinute', 120)
            ->where('plans.2.features', ['apiAccess' => true, 'ipAllowlist' => true, 'hourlyBackups' => true])
            ->where('plans.0.features.apiAccess', false)
            ->where('quotas.databases.used', 1)
            ->where('quotas.databases.limit', 2)
            ->where('quotas.databases.nearing', false)
            ->where('quotas.servers.used', 1)
            ->where('quotas.servers.reached', true));
});
