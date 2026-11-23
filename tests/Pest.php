<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit', 'Arch', 'Integration');

/**
 * Puts the team on the unlimited Business plan, for tests about something other than
 * plan limits (a Free team allows only one member).
 */
function onBusinessPlan(Team $team): Team
{
    Plan::query()->where('slug', 'business')->update(['stripe_price_id' => 'price_business_test']);
    $subscription = $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.uniqid(), 'stripe_status' => 'active']);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_business', 'stripe_price' => 'price_business_test', 'quantity' => 1]);

    return $team;
}

/** A new user with $role on the server's team, switched to that team. */
function serverMember(Server $server, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($server->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user;
}
