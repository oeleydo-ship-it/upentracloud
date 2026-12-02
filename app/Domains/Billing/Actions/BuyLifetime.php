<?php

declare(strict_types=1);

namespace App\Domains\Billing\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Teams\Models\Team;
use Illuminate\Validation\ValidationException;

/**
 * Sends the team to Stripe Checkout to buy a plan once, for good. A team without a
 * subscription starts its managed-server usage subscription in the same checkout; a
 * subscribed team keeps its subscription, which drops the plan item once the payment
 * arrives (GrantLifetime).
 */
final class BuyLifetime
{
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string the URL to send the customer to
     *
     * @throws ValidationException
     */
    public function handle(Team $team, Plan $plan): string
    {
        StartCheckout::ensureAvailable($plan, Plan::LIFETIME);

        $owned = $team->lifetime_plan_id === null ? null : Plan::query()->find($team->lifetime_plan_id);
        if ($owned !== null && $owned->sort >= $plan->sort) {
            throw ValidationException::withMessages(['plan' => "You already own {$owned->name} for life."]);
        }

        $subscribed = $team->subscription('default')?->valid() === true;
        $url = $this->gateway->lifetimeCheckoutUrl($team, $plan, ! $subscribed, route('teams.billing.show', $team).'?checkout=done', route('teams.billing.show', $team));
        $this->audit->record('billing.lifetime_checkout_started', $team, ['plan' => $plan->slug, 'from' => TeamPlan::for($team)->slug], $team);

        return $url;
    }
}
