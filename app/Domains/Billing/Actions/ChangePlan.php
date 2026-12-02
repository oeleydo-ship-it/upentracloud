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
 * Moves a subscribed team to another plan or billing period at once (Stripe prorates).
 * Downgrading never removes anything; items beyond the new limits stay, new ones are refused.
 * A running trial carries over.
 */
final class ChangePlan
{
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(Team $team, Plan $plan, string $interval = Plan::MONTH): void
    {
        StartCheckout::ensureAvailable($plan, $interval);
        StartCheckout::ensureNotOwnedForLife($team, $plan);

        if ($team->subscription('default')?->valid() !== true) {
            throw ValidationException::withMessages(['plan' => 'Add a card first: choose a plan to go to checkout.']);
        }

        $from = TeamPlan::for($team)->slug;
        $fromInterval = TeamPlan::interval($team);

        if ($from === $plan->slug && $fromInterval === $interval) {
            return;
        }

        $this->gateway->swapPlan($team, $plan, $interval);
        $this->audit->record('billing.plan_changed', $team, ['from' => $from, 'to' => $plan->slug, 'from_interval' => $fromInterval, 'to_interval' => $interval], $team);
    }
}
