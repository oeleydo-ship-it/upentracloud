<?php

declare(strict_types=1);

namespace App\Domains\Billing\Contracts;

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;

/**
 * Everything Upentra asks of the payment provider (spec §2: Stripe at launch, Paddle
 * later behind the same contract). The team is the customer.
 */
interface BillingGateway
{
    /** A hosted checkout page that subscribes the team to the plan plus managed-server usage. */
    public function checkoutUrl(Team $team, Plan $plan, string $successUrl, string $cancelUrl): string;

    /** The hosted page where the team manages its card and invoices. */
    public function portalUrl(Team $team, string $returnUrl): string;

    /** Moves an active subscription to another plan, keeping the usage item. */
    public function swapPlan(Team $team, Plan $plan): void;

    public function hasPaymentMethod(Team $team): bool;

    /**
     * Reports managed-server usage in units of $0.00001. `$identifier` makes the report
     * idempotent: the provider ignores a second report with the same identifier.
     */
    public function reportUsage(Team $team, int $units, string $identifier): void;

    /** Charges early once accrued usage reaches this amount. */
    public function setThreshold(Team $team, int $cents): void;
}
