<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use Illuminate\Validation\ValidationException;

/**
 * Database and user names go into SQL as identifiers, so they are limited to a
 * character set that can't break out of quoting, and system names are refused.
 */
final class DatabaseNames
{
    public const RESERVED = [
        'mysql', 'sys', 'information_schema', 'performance_schema', 'postgres', 'template0', 'template1',
        'root', 'upentra', 'admin', 'debian-sys-maint', 'mysql.sys', 'mysql.session', 'mysql.infoschema',
    ];

    /** @throws ValidationException */
    public static function validate(string $name, string $field): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) !== 1) {
            throw ValidationException::withMessages([$field => 'Use lowercase letters, numbers and underscores, starting with a letter.']);
        }

        if (in_array($name, self::RESERVED, true)) {
            throw ValidationException::withMessages([$field => "{$name} is reserved. Choose another name."]);
        }
    }
}
