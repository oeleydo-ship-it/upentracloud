<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Notifications\PaymentFailed;
use App\Domains\Billing\Notifications\ServersDeletedForNonPayment;
use App\Domains\Billing\Notifications\ServersResumed;
use App\Domains\Billing\Notifications\SubscriptionEnded;
use App\Domains\Billing\Services\ManagedServerBilling;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Notifications\TeamNotification;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Actions\ServerPower;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Teams whose managed servers aren't being paid for (spec §9.2). Two reasons:
 * `payment` (an invoice failed) and `no_subscription` (a subscription ended while managed
 * servers still run: the plan subscription for hourly servers, a server's own for monthly
 * ones). Steps: `grace` → after the grace days the team's managed
 * servers are powered off (`suspended`) → after a further period they and their apps are
 * deleted (`deleted`). Settling (paying, or subscribing again) powers them back on.
 *
 * Stripe delivers webhooks out of order and retries them, so Stripe's own state is asked
 * before starting, and again before every destructive step: a late "payment failed" for
 * an invoice that has since been paid can never suspend or delete anything.
 * Own-provider and BYO servers are never touched; billing emails go to the owners.
 */
final class Dunning
{
    public const PAYMENT = 'payment';

    public const NO_SUBSCRIPTION = 'no_subscription';

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly ServerPower $power,
        private readonly Notifier $notifier,
        private readonly BillingGateway $gateway,
        private readonly AuditLogger $audit,
    ) {}

    public function paymentFailed(Team $team): void
    {
        if (! $this->gateway->hasUnpaidInvoices($team)) {
            return; // arrived after the invoice was paid
        }

        if ($team->dunning_step !== null && $team->dunning_step !== 'deleted') {
            $team->forceFill(['dunning_reason' => self::PAYMENT])->save();

            return; // already in progress; Stripe retries send this again
        }

        $this->start($team, self::PAYMENT);
        self::owners($team, new PaymentFailed($team->name, $this->graceDays(), route('teams.billing.show', $team)));
    }

    public function invoicePaid(Team $team): void
    {
        if ($team->dunning_step === null || $this->stillOwed($team)) {
            return;
        }

        $this->settle($team);
    }

    /** Daily: starts, re-checks and advances dunning for every team that needs it. */
    public function enforce(): void
    {
        $this->startForUnsubscribedTeams();

        Team::query()->whereIn('dunning_step', ['grace', 'suspended'])->lazyById()->each(function (Team $team): void {
            if (! $this->stillOwed($team)) {
                $this->settle($team);

                return;
            }

            if ($team->dunning_step === 'grace' && $team->past_due_since?->lte(now()->subDays($this->graceDays()))) {
                $team->forceFill(['dunning_step' => 'suspended', 'suspended_at' => now()])->save();
            }

            if ($team->dunning_step !== 'suspended') {
                return;
            }

            // Re-swept every run: catches servers created or still provisioning after suspension.
            $this->suspendLive($team);

            if ($team->suspended_at?->lte(now()->subDays($this->deleteAfterDays()))) {
                $this->delete($team);
            }
        });
    }

    private function startForUnsubscribedTeams(): void
    {
        $teamIds = Server::withoutTeamScope()->where('mode', ServerMode::Managed)
            ->whereNotIn('status', [ServerStatus::Deleting, ServerStatus::Deleted])->distinct()->pluck('team_id');

        Team::query()->whereIn('id', $teamIds)->whereNull('dunning_step')->lazyById()->each(function (Team $team): void {
            if (app(ManagedServerBilling::class)->unpaid($team)->isEmpty()) {
                return;
            }

            $this->start($team, self::NO_SUBSCRIPTION);
            self::owners($team, new SubscriptionEnded($team->name, $this->graceDays(), route('teams.billing.show', $team)));
        });
    }

    private function start(Team $team, string $reason): void
    {
        $team->forceFill(['dunning_step' => 'grace', 'dunning_reason' => $reason, 'past_due_since' => now(), 'suspended_at' => null])->save();
        $this->audit->record('billing.dunning_started', $team, ['reason' => $reason], $team);
    }

    private function stillOwed(Team $team): bool
    {
        return $team->dunning_reason === self::NO_SUBSCRIPTION
            ? app(ManagedServerBilling::class)->unpaid($team)->isNotEmpty()
            : $this->gateway->hasUnpaidInvoices($team);
    }

    private function settle(Team $team): void
    {
        $resumed = [];
        foreach ($this->managed($team)->where('status', ServerStatus::Suspended) as $server) {
            try {
                $this->power->resume($server);
                $resumed[] = $server->name;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $team->forceFill(['dunning_step' => null, 'dunning_reason' => null, 'past_due_since' => null, 'suspended_at' => null])->save();
        $this->audit->record('billing.payment_recovered', $team, ['resumed' => $resumed], $team);

        if ($resumed !== []) {
            self::owners($team, new ServersResumed($team->name, $resumed, route('servers.index')));
        }
    }

    private function suspendLive(Team $team): void
    {
        foreach ($this->managed($team)->whereIn('status', [ServerStatus::Ready, ServerStatus::Offline]) as $server) {
            try {
                $this->power->suspend($server);
                $this->notifier->send($team, NotificationEvent::ServerSuspended, $server);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function delete(Team $team): void
    {
        $team->forceFill(['dunning_step' => 'deleted'])->save();
        $owner = User::query()->find($team->owner_id);
        $deleted = [];

        foreach ($this->managed($team)->whereNotIn('status', [ServerStatus::Deleting, ServerStatus::Deleted]) as $server) {
            try {
                foreach (Application::withoutTeamScope()->where('server_id', $server->id)->get() as $app) {
                    if ($owner !== null) {
                        app(DeleteApplication::class)->handle($app, $owner);
                    }
                }

                app(DeleteServer::class)->handle($server);
                $deleted[] = $server->name;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->audit->record('billing.servers_deleted', $team, ['servers' => $deleted], $team);

        if ($deleted !== []) {
            self::owners($team, new ServersDeletedForNonPayment($team->name, $deleted, route('teams.billing.show', $team)));
        }
    }

    /** @return Collection<int, Server> */
    private function managed(Team $team): Collection
    {
        return Server::withoutTeamScope()->where('team_id', $team->id)->where('mode', ServerMode::Managed)->get();
    }

    private static function owners(Team $team, TeamNotification $notification): void
    {
        Notification::send($team->members()->wherePivot('role', TeamRole::Owner->value)->get(), $notification);
    }

    private function graceDays(): int
    {
        return (int) $this->settings->get(PlatformSettingKey::BillingGraceDays);
    }

    private function deleteAfterDays(): int
    {
        return (int) $this->settings->get(PlatformSettingKey::BillingDeleteAfterDays);
    }
}
