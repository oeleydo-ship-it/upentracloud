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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

/**
 * Sends a team event to subscribed email members and webhook channels (Slack, Discord, Telegram).
 */
final class Notifier
{
    public function send(Team $team, NotificationEvent $event, Model $subject): void
    {
        $notification = self::notification($team, $event, $subject);

        $userIds = NotificationChannel::withoutTeamScope()
            ->where('team_id', $team->id)->where('type', 'email')
            ->whereHas('subscriptions', fn ($q) => $q->where('event', $event))
            ->pluck('user_id')
            ->filter();

        $recipients = User::query()->whereIn('id', $userIds)
            ->whereHas('teams', fn ($q) => $q->whereKey($team->id))
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        $this->sendWebhooks($team, $event, self::summaryText($team, $event, $subject));
    }

    private function sendWebhooks(Team $team, NotificationEvent $event, string $text): void
    {
        $channels = NotificationChannel::withoutTeamScope()
            ->where('team_id', $team->id)
            ->whereIn('type', ['slack', 'discord', 'telegram'])
            ->whereHas('subscriptions', fn ($q) => $q->where('event', $event))
            ->get();

        foreach ($channels as $channel) {
            $config = $channel->config ?? [];

            match ($channel->type) {
                'slack' => isset($config['webhook_url']) && is_string($config['webhook_url'])
                    ? Http::timeout(5)->post($config['webhook_url'], ['text' => $text])
                    : null,
                'discord' => isset($config['webhook_url']) && is_string($config['webhook_url'])
                    ? Http::timeout(5)->post($config['webhook_url'], ['content' => $text])
                    : null,
                'telegram' => isset($config['bot_token'], $config['chat_id']) && is_string($config['bot_token'])
                    ? Http::timeout(5)->post("https://api.telegram.org/bot{$config['bot_token']}/sendMessage", [
                        'chat_id' => $config['chat_id'],
                        'text' => $text,
                    ])
                    : null,
                default => null,
            };
        }
    }

    private static function summaryText(Team $team, NotificationEvent $event, Model $subject): string
    {
        $label = match (true) {
            $subject instanceof Deployment => "Application {$subject->application->name}",
            $subject instanceof Server => "Server {$subject->name}",
            $subject instanceof Domain => "Domain {$subject->hostname}",
            default => class_basename($subject),
        };

        return "[{$team->name}] {$event->value}: {$label}";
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
