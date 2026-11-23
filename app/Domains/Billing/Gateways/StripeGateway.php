<?php

declare(strict_types=1);

namespace App\Domains\Billing\Gateways;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use Laravel\Cashier\Cashier;
use RuntimeException;

/** Stripe through Cashier. Bound when a Stripe secret is configured. */
final class StripeGateway implements BillingGateway
{
    public function checkoutUrl(Team $team, Plan $plan, string $successUrl, string $cancelUrl): string
    {
        $session = $team->newSubscription('default', (string) $plan->stripe_price_id)
            ->meteredPrice(self::meteredPrice())
            ->checkout(['success_url' => $successUrl, 'cancel_url' => $cancelUrl])
            ->asStripeCheckoutSession();

        return (string) $session->url;
    }

    public function portalUrl(Team $team, string $returnUrl): string
    {
        $team->createOrGetStripeCustomer();

        return $team->billingPortalUrl($returnUrl);
    }

    public function swapPlan(Team $team, Plan $plan): void
    {
        $subscription = $team->subscription('default') ?? throw new RuntimeException('The team has no subscription.');

        // Listing both prices keeps the usage item; Cashier drops any item not listed.
        $subscription->swap([(string) $plan->stripe_price_id, self::meteredPrice()]);
    }

    /** Checkout stores the card on the subscription, so a valid subscription counts too. */
    public function hasPaymentMethod(Team $team): bool
    {
        return $team->hasDefaultPaymentMethod() || $team->subscription('default')?->valid() === true;
    }

    public function reportUsage(Team $team, int $cents, string $identifier): void
    {
        Cashier::stripe()->v2->billing->meterEvents->create([
            'event_name' => (string) config('billing.meter_event'),
            'payload' => ['stripe_customer_id' => (string) $team->stripeId(), 'value' => (string) $cents],
            'identifier' => $identifier,
        ]);
    }

    public function setThreshold(Team $team, int $cents): void
    {
        $team->subscription('default')?->updateStripeSubscription([
            'billing_thresholds' => ['amount_gte' => $cents, 'reset_billing_cycle_anchor' => false],
        ]);
    }

    private static function meteredPrice(): string
    {
        return (string) (config('billing.metered_price_id') ?? throw new RuntimeException('STRIPE_USAGE_PRICE is not set.'));
    }
}
