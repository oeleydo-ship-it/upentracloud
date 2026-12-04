<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Exceptions;

use RuntimeException;

/**
 * A Git host call failed. The message is customer copy, safe to show as-is.
 * $reconnect is true when only connecting the account again can fix it
 * (the host rejected the token, or the stored token can't be read).
 */
final class SourceControlException extends RuntimeException
{
    public bool $reconnect = false;

    public static function reconnect(string $message): self
    {
        $e = new self($message);
        $e->reconnect = true;

        return $e;
    }
}
