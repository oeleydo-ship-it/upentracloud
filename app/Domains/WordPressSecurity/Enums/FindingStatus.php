<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Enums;

enum FindingStatus: string
{
    case Open = 'open';
    case Ignored = 'ignored';
    case Resolved = 'resolved';
}
