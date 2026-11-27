<?php

declare(strict_types=1);

namespace App\Domains\Shared\Support;

/**
 * POSIX shell argument quoting for commands sent to Linux servers over SSH,
 * independent of the host OS running PHP (Windows escapeshellarg uses cmd.exe double quotes).
 */
final class Shell
{
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
