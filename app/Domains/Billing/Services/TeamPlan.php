<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;

/**
 * The plan a team is on: the one whose Stripe price (monthly or yearly, current or earlier)
 * is on its valid `default` subscription (Cashier's local copy, kept current by webhooks),
 * otherwise Free. Past-due subscriptions stay valid; dunning decides what happens to unpaid teams.
 */
final class TeamPlan
{
    public static function for(Team $team): Plan
    {
        return self::match($team)[0] ?? Plan::free();
    }

    /** The billing period the team pays for its plan: month, year, or null without a subscription. */
    public static function interval(Team $team): ?string
    {
        return self::match($team)[1] ?? null;
    }

    /** @return array{0: Plan, 1: string}|null */
    private static function match(Team $team): ?array
    {
        $subscription = $team->subscription('default');

        if ($subscription === null || ! $subscription->valid()) {
            return null;
        }

        return Plan::forPrices($subscription->items()->pluck('stripe_price')->map(fn ($p) => (string) $p)->all());
    }
}
