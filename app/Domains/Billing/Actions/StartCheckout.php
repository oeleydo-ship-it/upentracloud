<?php

declare(strict_types=1);

namespace App\Domains\Billing\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\Trials;
use App\Domains\Teams\Models\Team;
use Illuminate\Validation\ValidationException;

/**
 * Subscribes a team that has no subscription yet: Stripe Checkout for the plan (monthly or
 * yearly) plus the managed-server usage item, which also collects the card. A team's first
 * subscription gets the plan's free trial; a team on a trial without a card keeps what's left of it.
 */
final class StartCheckout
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
    public function handle(Team $team, Plan $plan, string $interval = Plan::MONTH): string
    {
        self::ensureAvailable($plan, $interval);
        self::ensureNotOwnedForLife($team, $plan);

        if ($team->subscription('default')?->valid() === true) {
            throw ValidationException::withMessages(['plan' => 'You already have a subscription. Change the plan instead.']);
        }

        $trialDays = self::trialDays($team, $plan);
        $url = $this->gateway->checkoutUrl($team, $plan, $interval, $trialDays, route('teams.billing.show', $team).'?checkout=done', route('teams.billing.show', $team));
        $this->audit->record('billing.checkout_started', $team, ['plan' => $plan->slug, 'interval' => $interval, 'trial_days' => $trialDays], $team);

        return $url;
    }

    /** A team that owns a plan for life only subscribes to higher ones. */
    public static function ensureNotOwnedForLife(Team $team, Plan $plan): void
    {
        $owned = $team->lifetime_plan_id === null ? null : Plan::query()->find($team->lifetime_plan_id);

        if ($owned !== null && $owned->sort >= $plan->sort) {
            throw ValidationException::withMessages(['plan' => "You own {$owned->name} for life. Choose a higher plan to pay more for it."]);
        }
    }

    /**
     * The plan's trial for a team (and owner) that never had one, or the rest of a running
     * trial without a card; otherwise 0 (Trials::checkoutDays).
     */
    public static function trialDays(Team $team, Plan $plan): int
    {
        return Trials::checkoutDays($team, $plan);
    }

    /** @throws ValidationException */
    public static function ensureAvailable(Plan $plan, string $interval = Plan::MONTH): void
    {
        if (! $plan->purchasable($interval)) {
            throw ValidationException::withMessages(['plan' => $interval === Plan::YEAR && $plan->purchasable()
                ? "This plan isn't available yearly yet."
                : "This plan isn't available yet."]);
        }

        if (config('billing.metered_price_id') === null || app(BillingGateway::class)->usagePriceProblem() !== null) {
            throw ValidationException::withMessages(['plan' => "Billing isn't set up yet."]);
        }
    }
}
