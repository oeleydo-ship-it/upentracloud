<?php

declare(strict_types=1);

namespace App\Domains\Platform\Enums;

enum PlatformSettingKey: string
{
    case ManagedServersEnabled = 'servers.managed.enabled';
    case OwnProviderServersEnabled = 'servers.own_provider.enabled';
    case ByoServersEnabled = 'servers.byo.enabled';
    case BillingGraceDays = 'billing.grace_days';
    case BillingDeleteAfterDays = 'billing.delete_after_days';
    case BillingThresholdCents = 'billing.threshold_cents';

    public function default(): mixed
    {
        return match ($this) {
            self::ManagedServersEnabled,
            self::OwnProviderServersEnabled,
            self::ByoServersEnabled => true,
            self::BillingGraceDays => (int) config('billing.grace_days'),
            self::BillingDeleteAfterDays => (int) config('billing.delete_after_days'),
            self::BillingThresholdCents => (int) config('billing.threshold_cents'),
        };
    }
}
