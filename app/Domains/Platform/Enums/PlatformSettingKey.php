<?php

declare(strict_types=1);

namespace App\Domains\Platform\Enums;

enum PlatformSettingKey: string
{
    case ManagedServersEnabled = 'servers.managed.enabled';
    case OwnProviderServersEnabled = 'servers.own_provider.enabled';
    case ByoServersEnabled = 'servers.byo.enabled';
    case DefaultManagedProvider = 'servers.managed.default_provider';
    case DefaultManagedRegion = 'servers.managed.default_region';
    case BillingGraceDays = 'billing.grace_days';
    case BillingDeleteAfterDays = 'billing.delete_after_days';
    case BillingThresholdCents = 'billing.threshold_cents';
    case WafEnabled = 'security.waf.enabled';
    case EmailVerificationEnabled = 'auth.email_verification.enabled';

    public function default(): mixed
    {
        return match ($this) {
            self::ManagedServersEnabled,
            self::OwnProviderServersEnabled,
            self::ByoServersEnabled,
            self::WafEnabled => true,
            self::EmailVerificationEnabled => ! app()->isLocal(),
            self::DefaultManagedProvider,
            self::DefaultManagedRegion => null,
            self::BillingGraceDays => (int) config('billing.grace_days'),
            self::BillingDeleteAfterDays => (int) config('billing.delete_after_days'),
            self::BillingThresholdCents => (int) config('billing.threshold_cents'),
        };
    }
}
