<?php

declare(strict_types=1);

namespace App\Domains\Billing\Contracts;

use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Carbon\CarbonInterface;

/**
 * Everything Upentra asks of the payment provider (spec §2: Stripe at launch, Paddle
 * later behind the same contract). The team is the customer.
 */
interface BillingGateway
{
    /**
     * A hosted checkout page that subscribes the team to the plan, billed each `$interval`
     * (Plan::MONTH or Plan::YEAR), plus managed-server usage, with `$trialDays` before the
     * first charge (0 for none).
     */
    public function checkoutUrl(Team $team, Plan $plan, string $interval, int $trialDays, string $successUrl, string $cancelUrl): string;

    /** The hosted page where the team manages its card and invoices. */
    public function portalUrl(Team $team, string $returnUrl): string;

    /** Moves an active subscription to another plan or billing period, keeping the usage item. */
    public function swapPlan(Team $team, Plan $plan, string $interval): void;

    /**
     * A hosted checkout page that sells the plan once, for its lifetime price. With
     * `$withUsageSubscription` it also starts the managed-server usage subscription, for a team
     * that has none. The session carries `upentra_lifetime_plan` metadata for the webhook.
     */
    public function lifetimeCheckoutUrl(Team $team, Plan $plan, bool $withUsageSubscription, string $successUrl, string $cancelUrl): string;

    /** Leaves only the usage item on the team's subscription: its plan is now paid for good. */
    public function dropPlanItems(Team $team): void;

    /** Adds the managed-server usage item to this subscription when it lacks it (yearly checkouts). */
    public function ensureUsageItem(Team $team, string $subscriptionId): void;

    public function hasPaymentMethod(Team $team): bool;

    /**
     * Reports managed-server usage in units of $0.00001. `$identifier` makes the report
     * idempotent: the provider ignores a second report with the same identifier. `$hour`
     * is the hour the usage belongs to, so a late report still lands in that hour's invoice.
     */
    public function reportUsage(Team $team, int $units, string $identifier, CarbonInterface $hour): void;

    /** Whether the team has an invoice whose payment failed and that is still open. */
    public function hasUnpaidInvoices(Team $team): bool;

    /** Charges early once accrued usage reaches this amount, on that Stripe subscription. */
    public function setThreshold(Team $team, int $cents, string $subscriptionId): void;

    /** Why the metered usage price can't bill reported usage correctly, or null when it can. */
    public function usagePriceProblem(): ?string;

    /** Cancels this Stripe subscription immediately (a duplicate from a second checkout). */
    public function cancelNow(Team $team, string $subscriptionId): void;

    /**
     * A hosted checkout page that starts the monthly subscription of one managed server, on
     * its own (type Server::subscriptionType(), metadata `upentra_server`), apart from the
     * team's plan. Works for teams on any plan, Free included.
     */
    public function serverCheckoutUrl(Team $team, Server $server, ManagedServerPlan $plan, string $successUrl, string $cancelUrl): string;

    /**
     * Ends a managed server's subscription now. The unused part of the month is credited to
     * the team's balance and used on its next invoice.
     */
    public function cancelServerSubscription(Team $team, Server $server): void;
}
