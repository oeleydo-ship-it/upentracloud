<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Notifications\CertificateExpiring;
use App\Domains\Notifications\Notifications\DeploymentFinished;
use App\Domains\Notifications\Notifications\ServerOffline;
use App\Domains\Notifications\Notifications\ServerOnline;
use App\Domains\Notifications\Notifications\ServerSuspended;
use App\Domains\Notifications\Notifications\TeamNotification;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

/**
 * Sends a team event to the members whose email channel subscribes to it. Membership is
 * checked at send time, so someone who left the team is never mailed.
 */
final class Notifier
{
    public function send(Team $team, NotificationEvent $event, Model $subject): void
    {
        $userIds = NotificationChannel::withoutTeamScope()
            ->where('team_id', $team->id)->where('type', 'email')
            ->whereHas('subscriptions', fn ($q) => $q->where('event', $event))
            ->pluck('user_id');

        $recipients = User::query()->whereIn('id', $userIds)
            ->whereHas('teams', fn ($q) => $q->whereKey($team->id))
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, self::notification($team, $event, $subject));
        }
    }

    private static function notification(Team $team, NotificationEvent $event, Model $subject): TeamNotification
    {
        return match (true) {
            $subject instanceof Deployment && in_array($event, [NotificationEvent::DeploymentFailed, NotificationEvent::DeploymentCompleted], true) => new DeploymentFinished(
                $subject->application->name,
                $team->name,
                $event === NotificationEvent::DeploymentFailed,
                $subject->failure_reason,
                route('apps.deployments.show', [$subject->application->ulid, $subject->ulid]),
            ),
            $subject instanceof Server && $event === NotificationEvent::ServerOffline => new ServerOffline($subject->name, $team->name, route('servers.show', $subject->ulid)),
            $subject instanceof Server && $event === NotificationEvent::ServerOnline => new ServerOnline($subject->name, $team->name, route('servers.show', $subject->ulid)),
            $subject instanceof Server && $event === NotificationEvent::ServerSuspended => new ServerSuspended($subject->name, $team->name, route('servers.show', $subject->ulid)),
            $subject instanceof Domain && $event === NotificationEvent::CertificateExpiring => new CertificateExpiring(
                $subject->hostname,
                $subject->application->name,
                $team->name,
                max(0, (int) floor(now()->diffInDays($subject->certificate_expires_at ?? now()))),
                route('apps.show', $subject->application->ulid),
            ),
            default => throw new InvalidArgumentException("No notification for {$event->value} about ".$subject::class.'.'),
        };
    }
}
