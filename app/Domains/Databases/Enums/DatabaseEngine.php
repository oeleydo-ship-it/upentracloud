<?php

declare(strict_types=1);

namespace App\Domains\Databases\Enums;

enum DatabaseEngine: string
{
    case MySql = 'mysql';
    case PostgreSql = 'postgresql';

    public function label(): string
    {
        return match ($this) {
            self::MySql => 'MySQL',
            self::PostgreSql => 'PostgreSQL',
        };
    }

    /** Both engines listen on localhost only. */
    public function port(): int
    {
        return match ($this) {
            self::MySql => 3306,
            self::PostgreSql => 5432,
        };
    }
}
