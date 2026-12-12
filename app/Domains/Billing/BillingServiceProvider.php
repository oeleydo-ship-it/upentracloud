<?php

declare(strict_types=1);

namespace App\Domains\Billing;

use App\Domains\Billing\Console\SweepTrialsCommand;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Listeners\StripeEventListener;
use App\Domains\Billing\Services\Dunning;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;
use Throwable;

final class BillingServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Without a Stripe secret (local, tests) payments are only recorded by the fake.
        $this->app->singleton(BillingGateway::class, fn () => config('cashier.secret')
            ? new StripeGateway
            : new FakeBillingGateway);

        // Cashier's stock migrations assume users; Upentra bills teams (its own migration).
        Cashier::ignoreRoutes();

        // An overdue team keeps its plan during the grace period; dunning (not a sudden
        // drop to Free limits) decides what happens if the payment never arrives.
        Cashier::keepPastDueSubscriptionsActive();
    }

    public function boot(): void
    {
        parent::boot();

        $this->applyRuntimeStripeConfig();

        if ($this->app->runningInConsole()) {
            $this->commands([SweepTrialsCommand::class]);
        }

        Cashier::useCustomerModel(Team::class);

        Event::listen(WebhookReceived::class, [StripeEventListener::class, 'received']);
        Event::listen(WebhookHandled::class, [StripeEventListener::class, 'handled']);

        Event::listen(PaymentFailed::class, function (PaymentFailed $event): void {
            $team = Team::query()->find($event->teamId);
            $team === null ?: app(Dunning::class)->paymentFailed($team);
        });
        Event::listen(InvoicePaid::class, function (InvoicePaid $event): void {
            $team = Team::query()->find($event->teamId);
            $team === null ?: app(Dunning::class)->invoicePaid($team);
        });
    }

    private function applyRuntimeStripeConfig(): void
    {
        try {
            if (! Schema::hasTable('platform_settings')) {
                return;
            }

            $settings = app(PlatformSettings::class);
            $key = $settings->get(PlatformSettingKey::StripeKey);
            $secret = self::decryptSetting($settings->get(PlatformSettingKey::StripeSecret));
            $webhookSecret = self::decryptSetting($settings->get(PlatformSettingKey::StripeWebhookSecret));
            $meteredPriceId = $settings->get(PlatformSettingKey::StripeMeteredPriceId);
            $meterEvent = $settings->get(PlatformSettingKey::StripeMeterEvent);

            $overrides = [];
            if (is_string($key) && trim($key) !== '') {
                $overrides['cashier.key'] = trim($key);
            }
            if (is_string($secret) && trim($secret) !== '') {
                $overrides['cashier.secret'] = trim($secret);
            }
            if (is_string($webhookSecret) && trim($webhookSecret) !== '') {
                $overrides['cashier.webhook.secret'] = trim($webhookSecret);
            }
            if (is_string($meteredPriceId) && trim($meteredPriceId) !== '') {
                $overrides['billing.metered_price_id'] = trim($meteredPriceId);
            }
            if (is_string($meterEvent) && trim($meterEvent) !== '') {
                $overrides['billing.meter_event'] = trim($meterEvent);
            }

            if ($overrides !== []) {
                config($overrides);
            }
        } catch (Throwable) {
            // Ignore during early boot/migrations.
        }
    }

    public static function decryptSetting(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (Throwable) {
            return $raw;
        }
    }
}
