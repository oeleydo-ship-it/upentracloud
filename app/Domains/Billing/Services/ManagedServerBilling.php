<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Subscription;
use Throwable;

/**
 * Monthly billing of managed servers: each server is its own Stripe subscription, at its
 * managed plan's price, apart from the team's platform plan, so teams on Free can buy them.
 *
 * A new server waits (Pending, payment_pending_at set) until its checkout is paid; only then
 * is it created at the provider. Deleting it cancels the subscription with a prorated credit.
 * Managed servers from before monthly billing have no managed plan and stay hourly.
 */
final class ManagedServerBilling
{
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly ProvisioningPipeline $pipeline,
        private readonly AuditLogger $audit,
    ) {}

    /** The Stripe checkout page for a server that waits for its first payment. */
    public function checkoutUrl(Server $server): string
    {
        if (! $server->awaitingPayment()) {
            throw ValidationException::withMessages(['server' => 'This server is already paid for.']);
        }

        $plan = ManagedServerPlan::query()->find($server->managed_plan_id);
        if ($plan === null || ! $plan->purchasable()) {
            throw ValidationException::withMessages(['server' => "This server's plan isn't on sale any more. Delete it and choose another size."]);
        }

        /** @var Team $team */
        $team = Team::query()->findOrFail($server->team_id);

        return $this->gateway->serverCheckoutUrl(
            $team,
            $server,
            $plan,
            route('servers.show', $server).'?paid=1',
            route('servers.show', $server),
        );
    }

    /**
     * The server's subscription is active (webhook): start creating it at the provider. Safe to
     * call again; only the first call for a waiting server starts anything.
     */
    public function paid(Team $team, string $serverUlid): void
    {
        $started = DB::transaction(function () use ($team, $serverUlid): ?Server {
            $server = Server::withoutTeamScope()->where('team_id', $team->id)->where('ulid', $serverUlid)->lockForUpdate()->first();

            if ($server === null || ! $server->awaitingPayment()) {
                return null;
            }

            $server->forceFill(['payment_pending_at' => null])->save();

            return $server;
        });

        if ($started === null) {
            return;
        }

        $this->audit->record('billing.server_paid', $started, ['name' => $started->name], $team);

        if ($started->status === ServerStatus::Pending) {
            $this->pipeline->start($started);
        }
    }

    /**
     * Ends the subscription of a monthly server that's being deleted. A failure stops the
     * delete, so a server is never removed while it keeps being billed.
     *
     * @throws ValidationException
     */
    public function cancel(Server $server): void
    {
        if (! $server->billedMonthly() || $server->awaitingPayment()) {
            return;
        }

        $team = Team::query()->find($server->team_id);
        if ($team === null) {
            return;
        }

        try {
            $this->gateway->cancelServerSubscription($team, $server);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['server' => "Couldn't stop this server's billing just now, so it wasn't deleted. Try again in a minute."]);
        }

        $this->audit->record('billing.server_subscription_cancelled', $server, ['name' => $server->name], $team);
    }

    /**
     * Managed servers this team runs without paying: hourly ones while the team has no valid
     * plan subscription (the usage item lives there), monthly ones whose own subscription ended.
     *
     * @return Collection<int, Server>
     */
    public function unpaid(Team $team): Collection
    {
        $planValid = $team->subscription('default')?->valid() === true;

        return Server::withoutTeamScope()->where('team_id', $team->id)->where('mode', ServerMode::Managed)
            ->whereNotIn('status', [ServerStatus::Deleting, ServerStatus::Deleted])
            ->whereNull('payment_pending_at')
            ->get()
            ->filter(fn (Server $server) => $server->billedMonthly()
                ? $team->subscription($server->subscriptionType())?->valid() !== true
                : ! $planValid)
            ->values();
    }

    /**
     * The team's monthly managed servers, for the billing page.
     *
     * @return list<array{ulid: string, name: string, plan: string|null, priceMonthly: string|null, status: string}>
     */
    public function summary(Team $team): array
    {
        $plans = ManagedServerPlan::query()->pluck('name', 'id');

        return Server::withoutTeamScope()->where('team_id', $team->id)->whereNotNull('managed_plan_id')
            ->whereNotIn('status', [ServerStatus::Deleting, ServerStatus::Deleted])->orderBy('name')->get()
            ->map(function (Server $server) use ($team, $plans): array {
                $subscription = $team->subscription($server->subscriptionType());

                return [
                    'ulid' => $server->ulid,
                    'name' => $server->name,
                    'plan' => $plans[$server->managed_plan_id] ?? null,
                    'priceMonthly' => $server->monthly_cap,
                    'status' => match (true) {
                        $server->awaitingPayment() => 'awaiting_payment',
                        $subscription instanceof Subscription && $subscription->pastDue() => 'past_due',
                        $subscription instanceof Subscription && $subscription->valid() => 'active',
                        default => 'ended',
                    },
                ];
            })->values()->all();
    }
}
