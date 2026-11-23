<?php

declare(strict_types=1);

namespace App\Domains\Billing\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use Illuminate\Validation\ValidationException;

/**
 * Subscribes a team that has no subscription yet: Stripe Checkout for the plan plus the
 * managed-server usage item, which also collects the card.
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
    public function handle(Team $team, Plan $plan): string
    {
        self::ensureAvailable($plan);

        if ($team->subscription('default')?->valid() === true) {
            throw ValidationException::withMessages(['plan' => 'You already have a subscription. Change the plan instead.']);
        }

        $url = $this->gateway->checkoutUrl($team, $plan, route('teams.billing.show', $team).'?checkout=done', route('teams.billing.show', $team));
        $this->audit->record('billing.checkout_started', $team, ['plan' => $plan->slug], $team);

        return $url;
    }

    /** @throws ValidationException */
    public static function ensureAvailable(Plan $plan): void
    {
        if (! $plan->purchasable()) {
            throw ValidationException::withMessages(['plan' => "This plan isn't available yet."]);
        }

        if (config('billing.metered_price_id') === null || app(BillingGateway::class)->usagePriceProblem() !== null) {
            throw ValidationException::withMessages(['plan' => "Billing isn't set up yet."]);
        }
    }
}
