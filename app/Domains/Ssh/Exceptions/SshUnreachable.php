<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Exceptions;

/**
 * Upentra couldn't open an SSH connection at all (no TCP connection or no SSH greeting),
 * as opposed to one that dropped mid-command. $reason says how it failed, so the
 * message can point at the likely cause: a wrong port, a firewall, or a busy server.
 */
final class SshUnreachable extends SshException
{
    /** The port actively refused: nothing listens there. */
    public const REFUSED = 'refused';

    /** No answer at all: a firewall dropping packets, a ban, or a server that froze. */
    public const TIMEOUT = 'timeout';

    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $reason = self::UNKNOWN,
    ) {
        $how = match ($reason) {
            self::REFUSED => ': the connection was refused',
            self::TIMEOUT => ': the connection timed out',
            default => '',
        };

        parent::__construct("Couldn't reach {$host} on SSH port {$port}{$how}.");
    }

    /** How a connection error from the socket or phpseclib failed. */
    public static function classify(string $error): string
    {
        return match (true) {
            preg_match('/refused/i', $error) === 1 => self::REFUSED,
            preg_match('/timed? ?out/i', $error) === 1 => self::TIMEOUT,
            default => self::UNKNOWN,
        };
    }
}
