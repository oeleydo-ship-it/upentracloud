<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Http\Middleware\RequireStepUp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit', 'Arch', 'Integration');

require_once __DIR__.'/Support/BuildBoostHelpers.php';
require_once __DIR__.'/Support/WordPressSecurityHelpers.php';

/**
 * Puts the team on the unlimited Business plan, for tests about something other than
 * plan limits (a Free team allows only one member).
 */
function onBusinessPlan(Team $team): Team
{
    Plan::query()->where('slug', 'business')->update(['stripe_price_id' => 'price_business_test']);

    return onPlan($team, 'price_business_test');
}

/** Gives the team an active `default` subscription on this Stripe price, plus the usage item. */
function onPlan(Team $team, string $price, string $status = 'active'): Team
{
    $subscription = $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.uniqid(), 'stripe_status' => $status]);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_plan', 'stripe_price' => $price, 'quantity' => 1]);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_usage', 'stripe_price' => 'price_usage']);

    return $team;
}

/**
 * A plain-text API token bound to $team (default: the user's current team), as the
 * settings page creates them. Send it with $this->withToken().
 *
 * @param  list<string>  $abilities
 */
function apiToken(User $user, array $abilities = ['read'], ?Team $team = null): string
{
    $token = $user->createToken('test', $abilities);
    $token->accessToken->forceFill(['team_id' => ($team ?? $user->currentTeam)->id])->save();

    return $token->plainTextToken;
}

/**
 * Marks the session as having confirmed the user's identity just now, for tests of routes
 * behind the `step-up` middleware that are about something else.
 */
function confirmedIdentity(): void
{
    test()->withSession([RequireStepUp::SESSION_KEY => now()->getTimestamp()]);
}

/** A new user with $role on the server's team, switched to that team. */
function serverMember(Server $server, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($server->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user;
}
