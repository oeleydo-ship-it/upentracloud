<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Backups\Models\Backup;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Model;

/**
 * What an in-app notice says about an event: severity, title, body, link, and the server
 * it concerns (for per-server muting). Plain strings only.
 */
final class NoticeContent
{
    private function __construct(
        public readonly string $severity,
        public readonly string $title,
        public readonly ?string $body,
        public readonly ?string $url,
        public readonly ?int $serverId,
    ) {}

    public static function for(NotificationEvent $event, Model $subject): self
    {
        return match (true) {
            $subject instanceof Deployment => new self(
                $event === NotificationEvent::DeploymentFailed ? 'critical' : 'info',
                $event === NotificationEvent::DeploymentFailed
                    ? "Deployment of {$subject->application->name} failed"
                    : "{$subject->application->name} deployed",
                $event === NotificationEvent::DeploymentFailed ? $subject->failure_reason : $subject->commit_message,
                route('apps.deployments.show', [$subject->application->ulid, $subject->ulid], false),
                $subject->application->server_id,
            ),
            $subject instanceof Server => new self(
                match ($event) {
                    NotificationEvent::ServerOffline => 'critical',
                    NotificationEvent::ServerSuspended => 'warning',
                    default => 'info',
                },
                match ($event) {
                    NotificationEvent::ServerOffline => "{$subject->name} is offline",
                    NotificationEvent::ServerOnline => "{$subject->name} is back online",
                    NotificationEvent::ServerSuspended => "{$subject->name} was suspended",
                    default => "{$subject->name}: {$event->label()}",
                },
                $event === NotificationEvent::ServerOffline ? 'The agent stopped reporting.' : null,
                route('servers.show', $subject->ulid, false),
                $subject->id,
            ),
            $subject instanceof Domain => new self(
                'warning',
                "Certificate for {$subject->hostname} expires soon",
                $subject->certificate_expires_at !== null ? 'Expires '.$subject->certificate_expires_at->toFormattedDateString().'.' : null,
                route('apps.show', $subject->application->ulid, false),
                $subject->application->server_id,
            ),
            $subject instanceof Alert => new self(
                $event === NotificationEvent::AlertResolved ? 'info' : ($subject->severity === AlertSeverity::Critical ? 'critical' : 'warning'),
                ($event === NotificationEvent::AlertResolved ? 'Resolved: ' : '').$subject->title,
                $subject->message,
                route('alerts.index', [], false),
                $subject->server_id,
            ),
            $subject instanceof Backup => new self(
                'critical',
                'Backup of '.($subject->database?->name ?? 'server files')." on {$subject->server->name} failed",
                $subject->failure_reason,
                route('backups.index', [], false),
                $subject->server_id,
            ),
            default => new self('info', $event->label(), null, null, null),
        };
    }
}
