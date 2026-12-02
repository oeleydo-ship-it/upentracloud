<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;

/**
 * The plan a team is on: the one whose Stripe price (monthly or yearly, current or earlier)
 * is on its valid `default` subscription (Cashier's local copy, kept current by webhooks),
 * or the lifetime plan it bought, whichever is higher; otherwise Free. Past-due subscriptions
 * stay valid; dunning decides what happens to unpaid teams.
 */
final class TeamPlan
{
    public static function for(Team $team): Plan
    {
        return self::match($team)[0] ?? Plan::free();
    }

    /** How the team pays for its plan: month, year, lifetime, or null when it's on Free without one. */
    public static function interval(Team $team): ?string
    {
        return self::match($team)[1] ?? null;
    }

    /** @return array{0: Plan, 1: string}|null */
    private static function match(Team $team): ?array
    {
        $subscription = $team->subscription('default');
        $subscribed = $subscription !== null && $subscription->valid()
            ? Plan::forPrices($subscription->items()->pluck('stripe_price')->map(fn ($p) => (string) $p)->all())
            : null;
        $lifetime = $team->lifetime_plan_id === null ? null : Plan::query()->find($team->lifetime_plan_id);

        if ($lifetime !== null && ($subscribed === null || $lifetime->sort >= $subscribed[0]->sort)) {
            return [$lifetime, Plan::LIFETIME];
        }

        return $subscribed;
    }
}
