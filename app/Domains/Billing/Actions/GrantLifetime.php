<?php

declare(strict_types=1);

namespace App\Domains\Billing\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Gives the team a plan for good once Stripe reports its lifetime payment. Idempotent:
 * Stripe retries and replays webhooks. A lower plan never replaces a higher one it owns.
 */
final class GrantLifetime
{
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Team $team, Plan $plan, string $checkoutSessionId): void
    {
        $granted = DB::transaction(function () use ($team, $plan): bool {
            $locked = Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $owned = $locked->lifetime_plan_id === null ? null : Plan::query()->find($locked->lifetime_plan_id);

            if ($owned !== null && $owned->sort >= $plan->sort) {
                return false;
            }

            $locked->forceFill(['lifetime_plan_id' => $plan->id, 'lifetime_purchased_at' => now()])->save();

            return true;
        });

        if (! $granted) {
            return;
        }

        $team->refresh();
        $this->audit->record('billing.lifetime_purchased', $team, ['plan' => $plan->slug, 'checkout_session' => $checkoutSessionId], $team);

        // Stop charging for a plan that's now paid for, unless the subscription is on a higher one.
        $subscription = $team->subscription('default');
        $subscribedPlan = $subscription !== null && $subscription->valid()
            ? Plan::forPrices($subscription->items()->pluck('stripe_price')->map(fn ($p) => (string) $p)->all())
            : null;

        if ($subscribedPlan !== null && $subscribedPlan[0]->sort <= $plan->sort) {
            $this->gateway->dropPlanItems($team);
        }
    }
}
