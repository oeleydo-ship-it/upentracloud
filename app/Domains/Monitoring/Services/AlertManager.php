<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Monitoring\Enums\AlertMetric;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Opens, updates and closes alerts. Dedupe: one unresolved alert per fingerprint; repeats
 * bump `occurrences`. Throttling: a notification goes out once when an alert opens; an
 * alert that resolved less than FLAP_MINUTES ago and fires again is reopened silently.
 */
final class AlertManager
{
    public const FLAP_MINUTES = 15;

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  array{type: string, severity: AlertSeverity, title: string, message?: string|null, metric?: AlertMetric|null, alert_rule_id?: int|null, value?: float|null}  $attributes
     */
    public function trigger(Server $server, string $fingerprint, array $attributes, bool $notify = true): Alert
    {
        $now = Date::now();

        $open = Alert::withoutTeamScope()->where('fingerprint', $fingerprint)
            ->whereIn('status', AlertStatus::unresolved())->latest('id')->first();

        if ($open !== null) {
            $open->forceFill([
                ...$this->updatable($attributes),
                'occurrences' => $open->occurrences + 1,
                'last_seen_at' => $now,
            ])->save();

            return $open;
        }

        $recent = Alert::withoutTeamScope()->where('fingerprint', $fingerprint)
            ->where('status', AlertStatus::Resolved)
            ->where('resolved_at', '>=', $now->copy()->subMinutes(self::FLAP_MINUTES))
            ->latest('id')->first();

        if ($recent !== null) {
            $recent->forceFill([
                ...$this->updatable($attributes),
                'status' => AlertStatus::Open,
                'occurrences' => $recent->occurrences + 1,
                'last_seen_at' => $now,
                'resolved_at' => null,
                'resolved_by' => null,
                'acknowledged_at' => null,
                'acknowledged_by' => null,
            ])->save();

            return $recent;
        }

        $alert = new Alert;
        $alert->forceFill([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'alert_rule_id' => $attributes['alert_rule_id'] ?? null,
            'type' => $attributes['type'],
            'metric' => $attributes['metric'] ?? null,
            'severity' => $attributes['severity'],
            'status' => AlertStatus::Open,
            'title' => $attributes['title'],
            'message' => $attributes['message'] ?? null,
            'value' => $attributes['value'] ?? null,
            'fingerprint' => $fingerprint,
            'opened_at' => $now,
            'last_seen_at' => $now,
        ])->save();

        if ($notify && $this->send($alert, NotificationEvent::AlertTriggered)) {
            $alert->forceFill(['last_notified_at' => $now])->save();
        }

        return $alert;
    }

    /** Closes the unresolved alert for this fingerprint, if any. */
    public function resolve(string $fingerprint, ?User $by = null, bool $notify = true): ?Alert
    {
        $alert = Alert::withoutTeamScope()->where('fingerprint', $fingerprint)
            ->whereIn('status', AlertStatus::unresolved())->latest('id')->first();

        return $alert === null ? null : $this->close($alert, $by, $notify);
    }

    public function close(Alert $alert, ?User $by = null, bool $notify = true): Alert
    {
        if ($alert->status === AlertStatus::Resolved) {
            return $alert;
        }

        $alert->forceFill([
            'status' => AlertStatus::Resolved,
            'resolved_at' => Date::now(),
            'resolved_by' => $by?->id,
        ])->save();

        // Only say "resolved" to people who were told it fired.
        if ($notify && $alert->last_notified_at !== null) {
            $this->send($alert, NotificationEvent::AlertResolved);
        }

        return $alert;
    }

    public function acknowledge(Alert $alert, User $by): Alert
    {
        if ($alert->status === AlertStatus::Open) {
            $alert->forceFill([
                'status' => AlertStatus::Acknowledged,
                'acknowledged_at' => Date::now(),
                'acknowledged_by' => $by->id,
            ])->save();
        }

        return $alert;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function updatable(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(['severity', 'title', 'message', 'value']));
    }

    /** A failing webhook must not stop alert evaluation; the failure is reported instead. */
    private function send(Alert $alert, NotificationEvent $event): bool
    {
        $team = Team::query()->find($alert->team_id);
        if ($team === null) {
            return false;
        }

        try {
            $this->notifier->send($team, $event, $alert);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
