<?php

declare(strict_types=1);

namespace App\Domains\Servers\Enums;

/**
 * Server lifecycle (spec §7). Every move is checked against the transition map.
 */
enum ServerStatus: string
{
    case Pending = 'pending';
    case Creating = 'creating';
    case WaitingForIp = 'waiting_for_ip';
    case Connecting = 'connecting';
    case Provisioning = 'provisioning';
    case Ready = 'ready';
    case Failed = 'failed';
    case Offline = 'offline';
    case Suspended = 'suspended';
    case Deleting = 'deleting';
    case Deleted = 'deleted';

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    /**
     * @return list<self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Creating, self::Connecting, self::Deleting],
            self::Creating => [self::WaitingForIp, self::Failed, self::Deleting],
            self::WaitingForIp => [self::Connecting, self::Failed, self::Deleting],
            self::Connecting => [self::Provisioning, self::Failed, self::Deleting],
            self::Provisioning => [self::Ready, self::Failed, self::Deleting],
            self::Ready => [self::Offline, self::Suspended, self::Deleting, self::Provisioning],
            self::Offline => [self::Ready, self::Suspended, self::Deleting],
            self::Suspended => [self::Ready, self::Deleting],
            self::Failed => [self::Creating, self::Connecting, self::Provisioning, self::Deleting],
            self::Deleting => [self::Deleted, self::Failed],
            self::Deleted => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Deleted;
    }

    /** Still being set up: pipeline steps may run. */
    public function isSettingUp(): bool
    {
        return in_array($this, [self::Pending, self::Creating, self::WaitingForIp, self::Connecting, self::Provisioning], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::WaitingForIp => 'Waiting for IP',
            default => ucfirst($this->value),
        };
    }
}
