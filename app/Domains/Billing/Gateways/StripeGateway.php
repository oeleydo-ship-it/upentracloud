<?php

declare(strict_types=1);

namespace App\Domains\Billing\Gateways;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Exceptions\SubscriptionUpdateFailure;
use Laravel\Cashier\Subscription;
use RuntimeException;
use Stripe\Exception\ApiErrorException;

/** Stripe through Cashier. Bound when a Stripe secret is configured. */
final class StripeGateway implements BillingGateway
{
    /**
     * Monthly: the plan and usage prices together. Yearly: Checkout can't create a
     * subscription whose items bill on different periods, so it gets the yearly price alone,
     * in flexible billing mode (which allows mixed periods), and ensureUsageItem() adds the
     * monthly usage price once the subscription.created webhook arrives.
     */
    public function checkoutUrl(Team $team, Plan $plan, string $interval, int $trialDays, string $successUrl, string $cancelUrl): string
    {
        $builder = $team->newSubscription('default', [(string) $plan->priceId($interval)]);
        $options = ['success_url' => $successUrl, 'cancel_url' => $cancelUrl];

        if ($interval === Plan::YEAR) {
            $options['subscription_data'] = ['billing_mode' => ['type' => 'flexible']];
        } else {
            $builder->meteredPrice(self::meteredPrice());
        }

        if ($trialDays > 0) {
            $builder->trialDays($trialDays);
        }

        return (string) $builder->checkout($options)->asStripeCheckoutSession()->url;
    }

    public function portalUrl(Team $team, string $returnUrl): string
    {
        $team->createOrGetStripeCustomer();

        return $team->billingPortalUrl($returnUrl);
    }

    public function swapPlan(Team $team, Plan $plan, string $interval): void
    {
        $subscription = $team->subscription('default') ?? throw new RuntimeException('The team has no subscription.');

        // A yearly plan beside the monthly usage price needs flexible billing mode; subscriptions
        // from monthly checkouts start in classic mode and are moved over once.
        if ($interval === Plan::YEAR && ! $subscription->usesFlexibleBilling()) {
            Cashier::stripe()->subscriptions->migrate($subscription->stripe_id, ['billing_mode' => ['type' => 'flexible']]);
        }

        // Listing both prices keeps the usage item; Cashier drops any item not listed.
        $subscription->swap([(string) $plan->priceId($interval), self::meteredPrice()]);
    }

    /**
     * Stripe Checkout in subscription mode takes one-time prices beside recurring ones, so a
     * team without a subscription pays the lifetime price and starts usage billing at once.
     */
    public function lifetimeCheckoutUrl(Team $team, Plan $plan, bool $withUsageSubscription, string $successUrl, string $cancelUrl): string
    {
        $lifetime = ['price' => (string) $plan->lifetime_stripe_price_id, 'quantity' => 1];
        $options = ['success_url' => $successUrl, 'cancel_url' => $cancelUrl, 'metadata' => ['upentra_lifetime_plan' => $plan->slug]];

        $checkout = $withUsageSubscription
            ? $team->newSubscription('default', [])->meteredPrice(self::meteredPrice())->checkout([...$options, 'line_items' => [$lifetime]])
            : $team->checkout([$lifetime], [...$options, 'mode' => 'payment', 'invoice_creation' => ['enabled' => true]]);

        return (string) $checkout->asStripeCheckoutSession()->url;
    }

    public function dropPlanItems(Team $team): void
    {
        $subscription = $team->subscription('default');

        if ($subscription === null || ! $subscription->valid() || $subscription->items()->where('stripe_price', '!=', self::meteredPrice())->doesntExist()) {
            return;
        }

        // Stripe credits the unused part of the plan's period on the next invoice.
        $subscription->swap([self::meteredPrice()]);
    }

    public function ensureUsageItem(Team $team, string $subscriptionId): void
    {
        $subscription = self::subscription($team, $subscriptionId);

        if ($subscription === null || $subscription->type !== 'default' || $subscription->hasPrice(self::meteredPrice())) {
            return;
        }

        try {
            // Metered prices take no quantity.
            $subscription->addPrice(self::meteredPrice(), null);
        } catch (SubscriptionUpdateFailure) {
            // Incomplete (unpaid) or already added by a concurrent webhook: a later event retries.
        }
    }

    /**
     * A card only counts together with a valid subscription that carries the usage item:
     * without it, managed-server usage would be reported but never billed.
     */
    public function hasPaymentMethod(Team $team): bool
    {
        $subscription = $team->subscription('default');

        return $subscription !== null && $subscription->valid() && $subscription->hasPrice(self::meteredPrice());
    }

    public function hasUnpaidInvoices(Team $team): bool
    {
        if (! $team->hasStripeId()) {
            return false;
        }

        $invoices = Cashier::stripe()->invoices->all(['customer' => (string) $team->stripeId(), 'status' => 'open', 'limit' => 20]);

        foreach ($invoices->data as $invoice) {
            if (($invoice->attempt_count ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    public function reportUsage(Team $team, int $units, string $identifier, CarbonInterface $hour): void
    {
        Cashier::stripe()->v2->billing->meterEvents->create([
            'event_name' => (string) config('billing.meter_event'),
            'payload' => ['stripe_customer_id' => (string) $team->stripeId(), 'value' => (string) $units],
            'identifier' => $identifier,
            // The hour's last second: inside the hour, and inside its billing period.
            'timestamp' => $hour->copy()->utc()->startOfHour()->addSeconds(3599)->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public function cancelNow(Team $team, string $subscriptionId): void
    {
        self::subscription($team, $subscriptionId)?->cancelNow();
    }

    public function setThreshold(Team $team, int $cents, string $subscriptionId): void
    {
        self::subscription($team, $subscriptionId)?->updateStripeSubscription([
            'billing_thresholds' => ['amount_gte' => $cents, 'reset_billing_cycle_anchor' => false],
        ]);
    }

    /**
     * Usage is reported in units of $0.00001 to the configured meter event, so the price must
     * be a USD metered price of 0.001 cents per unit on that meter; anything else bills wrong.
     * A good answer is cached for ten minutes; problems are re-checked on every call.
     */
    public function usagePriceProblem(): ?string
    {
        $priceId = config('billing.metered_price_id');
        if (! is_string($priceId) || $priceId === '') {
            return 'STRIPE_USAGE_PRICE isn\'t set.';
        }

        $event = (string) config('billing.meter_event');
        $key = "billing:usage-price-ok:{$priceId}:{$event}";
        if (Cache::get($key) === true) {
            return null;
        }

        try {
            $price = Cashier::stripe()->prices->retrieve($priceId);
            $meterId = $price->recurring->meter ?? null;
            $meterEvent = is_string($meterId) && $meterId !== '' ? (string) Cashier::stripe()->billing->meters->retrieve($meterId)->event_name : null;
        } catch (ApiErrorException $e) {
            return "Couldn't check the usage price ({$priceId}) with Stripe: {$e->getMessage()}";
        }

        $problem = match (true) {
            strtolower((string) $price->currency) !== 'usd' => "The usage price ({$priceId}) must be in USD.",
            ($price->recurring->usage_type ?? null) !== 'metered' || $meterEvent === null => "The usage price ({$priceId}) must be metered, on the meter for {$event}.",
            $meterEvent !== $event => "The usage price ({$priceId}) is on the meter for {$meterEvent}; usage is reported as {$event}.",
            ! is_numeric($amount = (string) $price->unit_amount_decimal) || bccomp($amount, '0.001', 12) !== 0 => "The usage price ({$priceId}) must cost 0.001 cents per unit; it costs {$price->unit_amount_decimal}.",
            default => null,
        };

        if ($problem === null) {
            Cache::put($key, true, now()->addMinutes(10));
        }

        return $problem;
    }

    public function serverCheckoutUrl(Team $team, Server $server, ManagedServerPlan $plan, string $successUrl, string $cancelUrl): string
    {
        return (string) $team->newSubscription($server->subscriptionType(), [(string) $plan->stripe_price_id])
            ->withMetadata(['upentra_server' => $server->ulid])
            ->checkout([
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => ['upentra_server' => $server->ulid],
            ])->asStripeCheckoutSession()->url;
    }

    /**
     * `prorate` credits the unused days; `invoice_now` closes the subscription with a final
     * (negative) invoice at once, which Stripe moves to the customer's balance, so the credit
     * is used on the team's next invoice even when it has no other subscription yet.
     */
    public function cancelServerSubscription(Team $team, Server $server): void
    {
        $subscription = $team->subscription($server->subscriptionType());

        if ($subscription === null || $subscription->ended()) {
            return;
        }

        Cashier::stripe()->subscriptions->cancel($subscription->stripe_id, ['prorate' => true, 'invoice_now' => true]);
        $subscription->markAsCanceled();
    }

    private static function subscription(Team $team, string $stripeId): ?Subscription
    {
        $subscription = $team->subscriptions()->where('stripe_id', $stripeId)->first();

        return $subscription instanceof Subscription ? $subscription : null;
    }

    private static function meteredPrice(): string
    {
        return (string) (config('billing.metered_price_id') ?? throw new RuntimeException('STRIPE_USAGE_PRICE is not set.'));
    }
}
