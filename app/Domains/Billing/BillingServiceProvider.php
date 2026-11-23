<?php

declare(strict_types=1);

namespace App\Domains\Billing;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Listeners\StripeEventListener;
use App\Domains\Billing\Services\Dunning;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Event;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;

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
}
