<?php

declare(strict_types=1);

namespace App\Domains\Platform\Enums;

enum PlatformSettingKey: string
{
    case ManagedServersEnabled = 'servers.managed.enabled';
    case OwnProviderServersEnabled = 'servers.own_provider.enabled';
    case ByoServersEnabled = 'servers.byo.enabled';

    public function default(): mixed
    {
        return match ($this) {
            self::ManagedServersEnabled,
            self::OwnProviderServersEnabled,
            self::ByoServersEnabled => true,
        };
    }
}
