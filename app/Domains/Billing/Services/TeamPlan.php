<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * The plan a team is on: the one whose Stripe price is on its valid `default`
 * subscription (Cashier's local copy, kept current by webhooks), otherwise Free.
 * Past-due subscriptions stay valid; dunning decides what happens to unpaid teams.
 */
final class TeamPlan
{
    public static function for(Team $team): Plan
    {
        $subscription = $team->subscription('default');

        if ($subscription !== null && $subscription->valid()) {
            $prices = $subscription->items()->pluck('stripe_price')->all();
            // Current prices, then earlier ones: re-pricing a plan keeps existing subscribers on it.
            $plan = Plan::query()->whereIn('stripe_price_id', $prices)->orderByDesc('sort')->first()
                ?? Plan::query()->whereIn('id', DB::table('plan_prices')->whereIn('stripe_price_id', $prices)->select('plan_id'))->orderByDesc('sort')->first();

            if ($plan !== null) {
                return $plan;
            }
        }

        return Plan::free();
    }
}
