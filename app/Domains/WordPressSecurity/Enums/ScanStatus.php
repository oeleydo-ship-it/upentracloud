<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Enums;

enum ScanStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return [self::Queued->value, self::Running->value];
    }
}
