<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;

/**
 * Renders the production environment as a .env file. Every value is double-quoted
 * with backslash, quote, dollar and newline escaped, so values can't break out of
 * their line or expand other variables.
 */
final class EnvRenderer
{
    public function render(Application $app): string
    {
        return $app->production()->variables()->get()
            ->map(fn (EnvironmentVariable $v) => $v->key.'='.self::quote($v->value))
            ->map(fn (string $line) => $line."\n")
            ->implode('');
    }

    public static function quote(string $value): string
    {
        return '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\r" => '',
            "\n" => '\\n',
        ]).'"';
    }
}
