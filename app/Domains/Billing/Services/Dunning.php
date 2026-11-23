<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Notifications\PaymentFailed;
use App\Domains\Billing\Notifications\ServersDeletedForNonPayment;
use App\Domains\Billing\Notifications\ServersResumed;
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
 * Unpaid invoices (spec §9.2): payment failed → `grace` → after the grace days the team's
 * managed servers are powered off (`suspended`) → after a further period they and their
 * apps are deleted (`deleted`). A paid invoice ends it and powers servers back on.
 * Own-provider and BYO servers are never touched: the team pays their provider directly.
 * Every step is idempotent and emails once; billing emails always go to the owners.
 */
final class Dunning
{
    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly ServerPower $power,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function paymentFailed(Team $team): void
    {
        if ($team->dunning_step !== null && $team->dunning_step !== 'deleted') {
            return; // already in progress; Stripe retries send this again
        }

        $team->forceFill(['dunning_step' => 'grace', 'past_due_since' => now(), 'suspended_at' => null])->save();
        $this->audit->record('billing.payment_failed', $team, [], $team);
        self::owners($team, new PaymentFailed($team->name, $this->graceDays(), route('teams.billing.show', $team)));
    }

    public function invoicePaid(Team $team): void
    {
        if ($team->dunning_step === null) {
            return;
        }

        $resumed = [];
        foreach ($this->managed($team)->where('status', ServerStatus::Suspended) as $server) {
            try {
                $this->power->resume($server);
                $resumed[] = $server->name;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $team->forceFill(['dunning_step' => null, 'past_due_since' => null, 'suspended_at' => null])->save();
        $this->audit->record('billing.payment_recovered', $team, ['resumed' => $resumed], $team);

        if ($resumed !== []) {
            self::owners($team, new ServersResumed($team->name, $resumed, route('servers.index')));
        }
    }

    /** Daily: moves teams whose grace or suspension period has ended to the next step. */
    public function enforce(): void
    {
        Team::query()->where('dunning_step', 'grace')->where('past_due_since', '<=', now()->subDays($this->graceDays()))
            ->each(fn (Team $team) => $this->suspend($team));

        Team::query()->where('dunning_step', 'suspended')->where('suspended_at', '<=', now()->subDays($this->deleteAfterDays()))
            ->each(fn (Team $team) => $this->delete($team));
    }

    private function suspend(Team $team): void
    {
        $team->forceFill(['dunning_step' => 'suspended', 'suspended_at' => now()])->save();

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

        foreach ($this->managed($team)->where('status', ServerStatus::Suspended) as $server) {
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
        $owners = $team->members()->wherePivot('role', TeamRole::Owner->value)->get();
        Notification::send($owners, $notification);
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
