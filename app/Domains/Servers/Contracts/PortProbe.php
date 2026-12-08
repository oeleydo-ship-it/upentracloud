<?php

declare(strict_types=1);

namespace App\Domains\Servers\Contracts;

/** Checks TCP ports and SSH host keys from the panel, without logging in. */
interface PortProbe
{
    /**
     * @return string|null null when the port accepted the connection, otherwise one of
     *                     SshUnreachable::REFUSED, ::TIMEOUT or ::UNKNOWN
     */
    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string;

    /**
     * Checks several ports at once, so ports a firewall drops don't add up their timeouts.
     *
     * @param  list<int>  $ports
     * @return array<int, string|null> port => null when open, otherwise how it failed
     */
    public function checkMany(string $host, array $ports, int $timeoutSeconds = 3): array;

    /** The SHA256 fingerprint of the SSH host key served on this port, or null when it isn't SSH. */
    public function hostKey(string $host, int $port, int $timeoutSeconds = 5): ?string;
}
