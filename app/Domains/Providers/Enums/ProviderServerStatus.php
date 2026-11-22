<?php

declare(strict_types=1);

namespace App\Domains\Providers\Enums;

enum ProviderServerStatus: string
{
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Off = 'off';
    case Unknown = 'unknown';
}
