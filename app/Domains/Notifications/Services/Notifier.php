<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Backups\Models\Backup;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Models\InboxNotice;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Models\NotificationMute;
use App\Domains\Notifications\Notifications\AlertNotice;
use App\Domains\Notifications\Notifications\BackupFailedNotice;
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
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Sends a team event to subscribed email members, every member's in-app inbox, and the team's
 * webhook (Slack, Discord, Telegram) and SMS channels. Members who muted the server get no email
 * or in-app notice about it.
 */
final class Notifier
{
    public function send(Team $team, NotificationEvent $event, Model $subject): void
    {
        $notification = self::notification($team, $event, $subject);
        $content = NoticeContent::for($event, $subject);

        // Members who muted the server this is about get neither email nor in-app notices.
        $muted = $content->serverId === null ? [] : NotificationMute::withoutTeamScope()
            ->where('team_id', $team->id)->where('server_id', $content->serverId)->pluck('user_id')->all();

        $userIds = NotificationChannel::withoutTeamScope()
            ->where('team_id', $team->id)->where('type', 'email')
            ->whereHas('subscriptions', fn ($q) => $q->where('event', $event))
            ->pluck('user_id')
            ->filter()
            ->reject(fn ($id) => in_array($id, $muted, true));

        $recipients = User::query()->whereIn('id', $userIds)
            ->whereHas('teams', fn ($q) => $q->whereKey($team->id))
            ->get();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        $this->inbox($team, $event, $content, $muted);
        $this->sendWebhooks($team, $event, self::summaryText($team, $event, $subject));
        $this->sendSms($team, $event, self::summaryText($team, $event, $subject));
    }

    /**
     * One in-app notice per member, whatever their email choices, except those who muted the server.
     *
     * @param  list<int>  $muted
     */
    private function inbox(Team $team, NotificationEvent $event, NoticeContent $content, array $muted): void
    {
        $now = now();
        $rows = $team->members()->pluck('users.id')
            ->reject(fn ($id) => in_array((int) $id, $muted, true))
            ->map(fn ($id) => [
                'ulid' => (string) Str::ulid(),
                'team_id' => $team->id,
                'user_id' => (int) $id,
                'event' => $event->value,
                'severity' => $content->severity,
                'title' => mb_substr($content->title, 0, 200),
                'body' => $content->body !== null ? mb_substr($content->body, 0, 500) : null,
                'url' => $content->url,
                'created_at' => $now,
            ])->values()->all();

        if ($rows !== []) {
            InboxNotice::withoutTeamScope()->insert($rows);
        }
    }

    /** Twilio SMS channels subscribed to this event. A failing send never stops the others. */
    private function sendSms(Team $team, NotificationEvent $event, string $text): void
    {
        $channels = NotificationChannel::withoutTeamScope()
            ->where('team_id', $team->id)->where('type', 'sms')
            ->whereHas('subscriptions', fn ($q) => $q->where('event', $event))
            ->get();

        foreach ($channels as $channel) {
            $c = $channel->config ?? [];
            if (! isset($c['account_sid'], $c['auth_token'], $c['from'], $c['to'])) {
                continue;
            }

            try {
                Http::timeout(10)->asForm()->withBasicAuth((string) $c['account_sid'], (string) $c['auth_token'])
                    ->post('https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) $c['account_sid']).'/Messages.json', [
                        'From' => $c['from'],
                        'To' => $c['to'],
                        'Body' => mb_substr($text, 0, 320),
                    ])->throw();
            } catch (\Throwable $e) {
                report($e);
            }
        }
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

            // Only the services' own webhook hosts, and no redirects: a channel must never make
            // the panel call an internal address (see WebhookUrl).
            $webhook = isset($config['webhook_url']) && is_string($config['webhook_url'])
                && WebhookUrl::allowed($channel->type, $config['webhook_url'])
                ? $config['webhook_url'] : null;

            match ($channel->type) {
                'slack' => $webhook !== null
                    ? Http::timeout(5)->withoutRedirecting()->post($webhook, ['text' => $text])
                    : null,
                'discord' => $webhook !== null
                    ? Http::timeout(5)->withoutRedirecting()->post($webhook, ['content' => $text])
                    : null,
                'telegram' => isset($config['bot_token'], $config['chat_id']) && is_string($config['bot_token'])
                    ? Http::timeout(5)->withoutRedirecting()->post("https://api.telegram.org/bot{$config['bot_token']}/sendMessage", [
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
            $subject instanceof Alert => "[{$subject->severity->label()}] {$subject->title}",
            $subject instanceof Backup => 'Backup of '.($subject->database?->name ?? 'server files')." on {$subject->server->name}",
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
            $subject instanceof Alert && in_array($event, [NotificationEvent::AlertTriggered, NotificationEvent::AlertResolved], true) => new AlertNotice(
                $subject->title,
                $subject->message,
                $subject->severity->label(),
                $team->name,
                $event === NotificationEvent::AlertResolved,
                route('alerts.index'),
            ),
            $subject instanceof Backup && $event === NotificationEvent::BackupFailed => new BackupFailedNotice(
                $subject->database?->name ?? 'server files',
                $subject->server->name,
                $team->name,
                $subject->failure_reason,
                route('backups.index'),
            ),
            default => throw new InvalidArgumentException("No notification for {$event->value} about ".$subject::class.'.'),
        };
    }
}
