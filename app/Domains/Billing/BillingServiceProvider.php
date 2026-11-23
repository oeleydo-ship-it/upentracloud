<?php

declare(strict_types=1);

namespace App\Domains\Billing;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Teams\Models\Team;
use Laravel\Cashier\Cashier;

final class BillingServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        // The Stripe gateway is bound once it exists (Task 4); until then and without a
        // Stripe key, payments are recorded by the fake.
        $this->app->singleton(BillingGateway::class, FakeBillingGateway::class);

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
    }
}
