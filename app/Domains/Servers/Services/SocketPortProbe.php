<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Servers\Contracts\PortProbe;
use App\Domains\Ssh\Exceptions\SshUnreachable;

final class SocketPortProbe implements PortProbe
{
    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        $target = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$host}]" : $host;
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("tcp://{$target}:{$port}", $errno, $errstr, $timeoutSeconds);

        if (is_resource($socket)) {
            fclose($socket);

            return null;
        }

        $message = (string) $errstr;

        return match (true) {
            $errno === 111 || $errno === 10061 => SshUnreachable::REFUSED,
            // PHP reports a connect timeout with errno 0 (or 110 / 10060 from the OS).
            $errno === 110 || $errno === 10060 || $errno === 0 => SshUnreachable::TIMEOUT,
            default => SshUnreachable::classify($message),
        };
    }
}
