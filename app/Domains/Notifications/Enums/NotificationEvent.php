<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Enums;

enum NotificationEvent: string
{
    case DeploymentFailed = 'deployment.failed';
    case DeploymentCompleted = 'deployment.completed';
    case ServerOffline = 'server.offline';
    case ServerOnline = 'server.online';
    case CertificateExpiring = 'certificate.expiring';
    case ServerSuspended = 'server.suspended';
    case AlertTriggered = 'alert.triggered';
    case AlertResolved = 'alert.resolved';
    case BackupFailed = 'backup.failed';

    public function label(): string
    {
        return match ($this) {
            self::DeploymentFailed => 'A deployment fails',
            self::DeploymentCompleted => 'A deployment succeeds',
            self::ServerOffline => 'A server goes offline',
            self::ServerOnline => 'A server comes back online',
            self::CertificateExpiring => 'A certificate expires in 14 days',
            self::ServerSuspended => 'A server is suspended',
            self::AlertTriggered => 'A monitoring alert fires',
            self::AlertResolved => 'A monitoring alert resolves',
            self::BackupFailed => 'A backup fails',
        };
    }

    public function enabledByDefault(): bool
    {
        return ! in_array($this, [self::DeploymentCompleted, self::AlertResolved], true);
    }

    /**
     * @return list<self>
     */
    public static function defaults(): array
    {
        return array_values(array_filter(self::cases(), fn (self $event) => $event->enabledByDefault()));
    }
}
