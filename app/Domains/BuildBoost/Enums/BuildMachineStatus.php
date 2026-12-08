<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Enums;

enum BuildMachineStatus: string
{
    case Waiting = 'waiting';
    case Creating = 'creating';
    case Ready = 'ready';
    case Destroyed = 'destroyed';
}
