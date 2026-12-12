<?php

declare(strict_types=1);

namespace App\Domains\Billing\Listeners;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\ManagedServerBilling;
use App\Domains\Billing\Actions\GrantLifetime;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\Trials;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;
use Laravel\Cashier\Subscription;

/**
 * Reacts to signature-verified Stripe webhooks. Unknown customers are ignored. Stripe
 * retries and replays events, so everything here (and in the event handlers) is idempotent.
 */
final class StripeEventListener
{
    public function __construct(private readonly BillingGateway $gateway) {}

    /** Invoice and checkout events need no local subscription sync, so they're handled on arrival. */
    public function received(WebhookReceived $event): void
    {
        $type = $event->payload['type'] ?? null;

        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            self::lifetimePurchase($event->payload);

            return;
        }

        if ($type === 'customer.subscription.trial_will_end') {
            self::trialWillEnd($event->payload);

            return;
        }

        if (! in_array($type, ['invoice.payment_failed', 'invoice.paid'], true)) {
            return;
        }

        $team = self::team($event->payload);

        if ($team !== null) {
            $type === 'invoice.paid' ? InvoicePaid::dispatch($team->id) : PaymentFailed::dispatch($team->id);
        }
    }

    /** Subscription events, after Cashier has synced its local copy. */
    public function handled(WebhookHandled $event): void
    {
        $type = $event->payload['type'] ?? null;

        if ($type === 'customer.subscription.deleted') {
            self::subscriptionDeleted($event->payload);

            return;
        }

        if (! in_array($type, ['customer.subscription.created', 'customer.subscription.updated'], true)) {
            return;
        }

        $team = self::team($event->payload);
        $object = $event->payload['data']['object'];
        $subscriptionId = (string) ($object['id'] ?? '');

        if ($team === null || $subscriptionId === '' || in_array($object['status'] ?? null, ['canceled', 'incomplete_expired'], true)) {
            return;
        }

        // A managed server's own subscription: once it's paid the server is created. None of the
        // plan subscription's handling below (duplicates, usage item, threshold) applies to it.
        $local = $team->subscriptions()->where('stripe_id', $subscriptionId)->first();
        $localType = $local instanceof Subscription ? (string) $local->type : (string) ($object['metadata']['type'] ?? 'default');

        if (str_starts_with($localType, 'server_')) {
            if (in_array($object['status'] ?? null, ['active', 'trialing'], true)) {
                app(ManagedServerBilling::class)->paid($team, substr($localType, strlen('server_')));
            }

            return;
        }

        // A second checkout (two tabs, a back button) would bill plan and usage twice.
        if ($type === 'customer.subscription.created' && self::otherValidDefault($team, $subscriptionId)) {
            $this->gateway->cancelNow($team, $subscriptionId);
            app(AuditLogger::class)->record('billing.duplicate_subscription_cancelled', $team, ['subscription' => $subscriptionId], $team);

            return;
        }

        // A card trial uses up the team's and its owner's trial; a trial without a card is over.
        if (in_array($object['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            app(Trials::class)->subscribed($team, ($object['status'] ?? null) === 'trialing');
        }

        // Yearly checkouts can't carry the monthly usage price; it's added here. Adding it sends
        // another subscription.updated, which then finds it there.
        if (in_array($object['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            $this->gateway->ensureUsageItem($team, $subscriptionId);
        }

        $threshold = (int) app(PlatformSettings::class)->get(PlatformSettingKey::BillingThresholdCents);
        $current = $object['billing_thresholds']['amount_gte'] ?? null;

        // Only when it differs: setting it triggers another subscription.updated webhook.
        if ($current !== $threshold) {
            $this->gateway->setThreshold($team, $threshold, $subscriptionId);
        }
    }

    /**
     * A paid checkout that sold a lifetime plan (BuyLifetime puts the plan in its metadata).
     * Delayed payment methods complete unpaid and report async_payment_succeeded later.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function lifetimePurchase(array $payload): void
    {
        $session = $payload['data']['object'] ?? [];
        $slug = $session['metadata']['upentra_lifetime_plan'] ?? null;

        if (! is_string($slug) || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $team = self::team($payload);
        $plan = Plan::query()->where('slug', $slug)->first();

        if ($team !== null && $plan !== null) {
            app(GrantLifetime::class)->handle($team, $plan, (string) ($session['id'] ?? ''));
        }
    }

    /**
     * Stripe sends this three days before a card trial ends (and when it's ended early).
     *
     * @param  array<string, mixed>  $payload
     */
    private static function trialWillEnd(array $payload): void
    {
        $object = $payload['data']['object'] ?? [];
        $team = self::team($payload);
        $end = $object['trial_end'] ?? null;

        if ($team !== null && is_numeric($end) && ($object['metadata']['type'] ?? 'default') === 'default' && ($object['status'] ?? null) === 'trialing') {
            app(Trials::class)->cardTrialEndsSoon($team, Carbon::createFromTimestamp((int) $end), self::planName($object));
        }
    }

    /**
     * A plan subscription that ended during its trial, or right at its end (cancelled before
     * the first charge): the team is back on Free and owners are told so.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function subscriptionDeleted(array $payload): void
    {
        $object = $payload['data']['object'] ?? [];
        $team = self::team($payload);
        $trialEnd = $object['trial_end'] ?? null;
        $endedAt = $object['ended_at'] ?? $object['canceled_at'] ?? null;

        if ($team === null || ! is_numeric($trialEnd) || ! is_numeric($endedAt) || (int) $endedAt > (int) $trialEnd + 3600) {
            return;
        }

        $local = $team->subscriptions()->where('stripe_id', (string) ($object['id'] ?? ''))->first();

        if (! $local instanceof Subscription || $local->type !== 'default') {
            return;
        }

        app(Trials::class)->cardTrialCancelled($team, self::planName($object) ?? 'paid plan');
    }

    /**
     * The plan a Stripe subscription object's prices belong to.
     *
     * @param  array<string, mixed>  $object
     */
    private static function planName(array $object): ?string
    {
        $prices = collect($object['items']['data'] ?? [])->map(fn ($item) => (string) ($item['price']['id'] ?? ''))->filter()->values()->all();

        return Plan::forPrices($prices)[0]->name ?? null;
    }

    private static function otherValidDefault(Team $team, string $subscriptionId): bool
    {
        return $team->subscriptions()->where('type', 'default')->where('stripe_id', '!=', $subscriptionId)->get()
            ->contains(fn ($subscription) => $subscription instanceof Subscription && $subscription->valid());
    }

    /** @param  array<string, mixed>  $payload */
    private static function team(array $payload): ?Team
    {
        $customer = $payload['data']['object']['customer'] ?? null;

        return is_string($customer) && $customer !== '' ? Team::query()->where('stripe_id', $customer)->first() : null;
    }
}
