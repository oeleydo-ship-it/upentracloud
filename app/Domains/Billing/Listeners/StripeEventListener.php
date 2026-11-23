<?php

declare(strict_types=1);

namespace App\Domains\Billing\Listeners;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Teams\Models\Team;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;

/**
 * Reacts to signature-verified Stripe webhooks. Unknown customers are ignored. Stripe
 * retries and replays events, so everything here (and in the event handlers) is idempotent.
 */
final class StripeEventListener
{
    public function __construct(private readonly BillingGateway $gateway) {}

    /** Invoice events need no local subscription sync, so they're handled on arrival. */
    public function received(WebhookReceived $event): void
    {
        $type = $event->payload['type'] ?? null;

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

        if (! in_array($type, ['customer.subscription.created', 'customer.subscription.updated'], true)) {
            return;
        }

        $team = self::team($event->payload);
        $threshold = (int) app(PlatformSettings::class)->get(PlatformSettingKey::BillingThresholdCents);
        $current = $event->payload['data']['object']['billing_thresholds']['amount_gte'] ?? null;

        // Only when it differs: setting it triggers another subscription.updated webhook.
        if ($team !== null && $current !== $threshold) {
            $this->gateway->setThreshold($team, $threshold);
        }
    }

    /** @param  array<string, mixed>  $payload */
    private static function team(array $payload): ?Team
    {
        $customer = $payload['data']['object']['customer'] ?? null;

        return is_string($customer) && $customer !== '' ? Team::query()->where('stripe_id', $customer)->first() : null;
    }
}
