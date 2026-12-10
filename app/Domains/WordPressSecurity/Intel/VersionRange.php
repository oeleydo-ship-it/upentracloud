<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Intel;

/**
 * Whether a version falls in a Wordfence Intelligence range object
 * (`from_version`, `from_inclusive`, `to_version`, `to_inclusive`; `*` means unbounded).
 * A version that doesn't start with a number (empty, "trunk") never matches: an unreadable
 * version must not be reported as vulnerable.
 */
final class VersionRange
{
    /** @param  array{from_version?: string, from_inclusive?: bool, to_version?: string, to_inclusive?: bool}  $range */
    public static function contains(array $range, string $version): bool
    {
        $version = self::normalize($version);
        if ($version === null) {
            return false;
        }

        $from = (string) ($range['from_version'] ?? '*');
        $to = (string) ($range['to_version'] ?? '*');

        if ($from !== '*') {
            $bound = self::normalize($from);
            if ($bound === null) {
                return false;
            }
            $cmp = version_compare($version, $bound);
            if ($cmp < 0 || ($cmp === 0 && ! ($range['from_inclusive'] ?? true))) {
                return false;
            }
        }

        if ($to !== '*') {
            $bound = self::normalize($to);
            if ($bound === null) {
                return false;
            }
            $cmp = version_compare($version, $bound);
            if ($cmp > 0 || ($cmp === 0 && ! ($range['to_inclusive'] ?? true))) {
                return false;
            }
        }

        return true;
    }

    /** Compares two versions after normalising both; null when either can't be read. */
    public static function compare(string $a, string $b): ?int
    {
        $a = self::normalize($a);
        $b = self::normalize($b);

        return $a === null || $b === null ? null : version_compare($a, $b);
    }

    /** "v1.2" → "1.2.0"; "5.0-beta" → "5.0.0-beta"; null for anything not starting with a number. */
    public static function normalize(string $version): ?string
    {
        $version = ltrim(trim($version), 'vV');

        if (preg_match('/^(\d+(?:\.\d+)*)(.*)$/', $version, $m) !== 1) {
            return null;
        }

        $parts = explode('.', $m[1]);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        return implode('.', $parts).$m[2];
    }
}
