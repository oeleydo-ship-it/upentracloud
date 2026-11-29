<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Jobs\WarnNearPlanLimits;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Notifications\PlanLimitNearing;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter']); // 15 apps
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->admin = User::factory()->create();
    $this->team->members()->attach($this->admin, ['role' => TeamRole::Admin->value]);
    onPlan($this->team, 'price_starter');
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id]);
});

function teamApps(Team $team, Server $server, int $count): void
{
    Application::factory()->count($count)->create(['team_id' => $team->id, 'server_id' => $server->id]);
}

it('emails the owners once a month when a quota passes 80 percent', function () {
    teamApps($this->team, $this->server, 12);

    (new WarnNearPlanLimits)->handle();
    (new WarnNearPlanLimits)->handle();

    Notification::assertSentToTimes($this->owner, PlanLimitNearing::class, 1);
    Notification::assertSentTo($this->owner, PlanLimitNearing::class, fn (PlanLimitNearing $n) => $n->summary === "You've used 12 of 15 apps on the Starter plan.");
    Notification::assertNotSentTo($this->admin, PlanLimitNearing::class);
});

it('warns again next month', function () {
    teamApps($this->team, $this->server, 12);
    (new WarnNearPlanLimits)->handle();

    Date::setTestNow(now()->addMonthNoOverflow()->startOfMonth()->addDay());
    (new WarnNearPlanLimits)->handle();

    Notification::assertSentToTimes($this->owner, PlanLimitNearing::class, 2);
});

it('does not warn below 80 percent or for unlimited quotas', function () {
    teamApps($this->team, $this->server, 11);

    $unlimited = onBusinessPlan(Team::factory()->create());
    teamApps($unlimited, Server::factory()->ready()->create(['team_id' => $unlimited->id]), 20);

    (new WarnNearPlanLimits)->handle();
    Notification::assertNothingSent();
});
