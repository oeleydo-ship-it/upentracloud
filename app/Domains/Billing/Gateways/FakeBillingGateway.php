<?php

declare(strict_types=1);

namespace App\Domains\Billing\Gateways;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use RuntimeException;

/** Records what would be sent to Stripe. Used in tests and when no Stripe key is set. */
final class FakeBillingGateway implements BillingGateway
{
    /** @var list<array{team: int, plan: string}> */
    public array $checkouts = [];

    /** @var list<array{team: int, plan: string}> */
    public array $swaps = [];

    /** @var list<array{team: int, cents: int, identifier: string}> */
    public array $reported = [];

    /** @var array<int, int> team id => cents */
    public array $thresholds = [];

    public bool $paymentMethod = true;

    /** @var list<string> identifiers whose report fails, as if Stripe were unreachable */
    public array $failing = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(BillingGateway::class, $fake);

        return $fake;
    }

    public function checkoutUrl(Team $team, Plan $plan, string $successUrl, string $cancelUrl): string
    {
        $this->checkouts[] = ['team' => $team->id, 'plan' => $plan->slug];

        return 'https://checkout.stripe.test/'.$plan->slug;
    }

    public function portalUrl(Team $team, string $returnUrl): string
    {
        return 'https://billing.stripe.test/portal';
    }

    public function swapPlan(Team $team, Plan $plan): void
    {
        $this->swaps[] = ['team' => $team->id, 'plan' => $plan->slug];
    }

    public function hasPaymentMethod(Team $team): bool
    {
        return $this->paymentMethod;
    }

    public function reportUsage(Team $team, int $cents, string $identifier): void
    {
        if (in_array($identifier, $this->failing, true)) {
            throw new RuntimeException('Stripe is unreachable.');
        }

        $this->reported[] = ['team' => $team->id, 'cents' => $cents, 'identifier' => $identifier];
    }

    public function setThreshold(Team $team, int $cents): void
    {
        $this->thresholds[$team->id] = $cents;
    }
}
