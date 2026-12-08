<?php

declare(strict_types=1);

namespace App\Domains\Servers\Contracts;

/** Checks whether a TCP port accepts connections, without speaking any protocol on it. */
interface PortProbe
{
    /**
     * @return string|null null when the port accepted the connection, otherwise one of
     *                     SshUnreachable::REFUSED, ::TIMEOUT or ::UNKNOWN
     */
    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string;
}
