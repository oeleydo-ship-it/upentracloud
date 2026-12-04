<?php

declare(strict_types=1);

namespace App\Domains\Billing\Gateways;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Models\Plan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Carbon\CarbonInterface;
use RuntimeException;

/** Records what would be sent to Stripe. Used in tests and when no Stripe key is set. */
final class FakeBillingGateway implements BillingGateway
{
    /** @var list<array{team: int, plan: string, interval?: string, trialDays?: int}> */
    public array $checkouts = [];

    /** @var list<array{team: int, plan: string, interval?: string}> */
    public array $swaps = [];

    /** @var list<string> subscriptions the usage item was added to */
    public array $usageItemsAdded = [];

    /** @var list<array{team: int, plan: string, withUsage: bool}> */
    public array $lifetimeCheckouts = [];

    /** @var list<int> teams whose plan items were dropped */
    public array $droppedPlanItems = [];

    /** @var list<array{team: int, units: int, identifier: string, at: string}> */
    public array $reported = [];

    /** @var array<int, int> team id => cents */
    public array $thresholds = [];

    /** @var list<string> subscriptions the threshold was set on */
    public array $thresholdSubscriptions = [];

    /** @var list<string> */
    public array $cancelled = [];

    /** @var list<array{team: int, server: string, plan: string}> */
    public array $serverCheckouts = [];

    /** @var list<string> servers whose subscription was cancelled, with proration */
    public array $serverCancellations = [];

    /** Cancelling a server subscription fails, as if Stripe were unreachable. */
    public bool $cancelFails = false;

    public bool $paymentMethod = true;

    public ?string $usagePriceProblem = null;

    /** What Stripe would say about open, failed invoices. */
    public bool $unpaid = true;

    /** @var list<string> identifiers whose report fails, as if Stripe were unreachable */
    public array $failing = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(BillingGateway::class, $fake);

        return $fake;
    }

    public function checkoutUrl(Team $team, Plan $plan, string $interval, int $trialDays, string $successUrl, string $cancelUrl): string
    {
        $this->checkouts[] = ['team' => $team->id, 'plan' => $plan->slug]
            + ($interval === Plan::MONTH ? [] : ['interval' => $interval])
            + ($trialDays === 0 ? [] : ['trialDays' => $trialDays]);

        return 'https://checkout.stripe.test/'.$plan->slug;
    }

    public function portalUrl(Team $team, string $returnUrl): string
    {
        return 'https://billing.stripe.test/portal';
    }

    public function swapPlan(Team $team, Plan $plan, string $interval): void
    {
        $this->swaps[] = ['team' => $team->id, 'plan' => $plan->slug] + ($interval === Plan::MONTH ? [] : ['interval' => $interval]);
    }

    public function lifetimeCheckoutUrl(Team $team, Plan $plan, bool $withUsageSubscription, string $successUrl, string $cancelUrl): string
    {
        $this->lifetimeCheckouts[] = ['team' => $team->id, 'plan' => $plan->slug, 'withUsage' => $withUsageSubscription];

        return 'https://checkout.stripe.test/lifetime/'.$plan->slug;
    }

    public function dropPlanItems(Team $team): void
    {
        $this->droppedPlanItems[] = $team->id;
    }

    public function ensureUsageItem(Team $team, string $subscriptionId): void
    {
        $this->usageItemsAdded[] = $subscriptionId;
    }

    public function hasPaymentMethod(Team $team): bool
    {
        return $this->paymentMethod;
    }

    public function reportUsage(Team $team, int $units, string $identifier, CarbonInterface $hour): void
    {
        if (in_array($identifier, $this->failing, true)) {
            throw new RuntimeException('Stripe is unreachable.');
        }

        $this->reported[] = ['team' => $team->id, 'units' => $units, 'identifier' => $identifier, 'at' => $hour->format('Y-m-d H:i:s')];
    }

    public function hasUnpaidInvoices(Team $team): bool
    {
        return $this->unpaid;
    }

    public function setThreshold(Team $team, int $cents, string $subscriptionId): void
    {
        $this->thresholds[$team->id] = $cents;
        $this->thresholdSubscriptions[] = $subscriptionId;
    }

    public function usagePriceProblem(): ?string
    {
        return $this->usagePriceProblem;
    }

    public function cancelNow(Team $team, string $subscriptionId): void
    {
        $this->cancelled[] = $subscriptionId;
    }

    public function serverCheckoutUrl(Team $team, Server $server, ManagedServerPlan $plan, string $successUrl, string $cancelUrl): string
    {
        $this->serverCheckouts[] = ['team' => $team->id, 'server' => $server->ulid, 'plan' => $plan->ulid];

        return 'https://checkout.stripe.test/server/'.$server->ulid;
    }

    public function cancelServerSubscription(Team $team, Server $server): void
    {
        if ($this->cancelFails) {
            throw new RuntimeException('Stripe is unreachable.');
        }

        $this->serverCancellations[] = $server->ulid;
        $team->subscription($server->subscriptionType())?->markAsCanceled();
    }
}
