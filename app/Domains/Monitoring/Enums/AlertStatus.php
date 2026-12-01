<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Enums;

enum AlertStatus: string
{
    case Open = 'open';
    case Acknowledged = 'acknowledged';
    case Resolved = 'resolved';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public static function unresolved(): array
    {
        return [self::Open, self::Acknowledged];
    }
}
