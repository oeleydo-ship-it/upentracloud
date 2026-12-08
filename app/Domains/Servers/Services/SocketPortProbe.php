<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Servers\Contracts\PortProbe;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use App\Domains\Ssh\KeyGenerator;
use phpseclib3\Net\SSH2;
use Throwable;

final class SocketPortProbe implements PortProbe
{
    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('tcp://'.self::target($host).":{$port}", $errno, $errstr, $timeoutSeconds);

        if (is_resource($socket)) {
            fclose($socket);

            return null;
        }

        return self::reason($errno, $errstr);
    }

    public function checkMany(string $host, array $ports, int $timeoutSeconds = 3): array
    {
        $results = [];
        /** @var array<int, array{0: resource, 1: int}> $pending */
        $pending = [];

        foreach (array_values(array_unique($ports)) as $port) {
            $errno = 0;
            $errstr = '';
            $socket = @stream_socket_client('tcp://'.self::target($host).":{$port}", $errno, $errstr, $timeoutSeconds,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);

            if (! is_resource($socket)) {
                $results[$port] = self::reason($errno, $errstr);

                continue;
            }

            $pending[(int) $socket] = [$socket, $port];
        }

        $deadline = microtime(true) + $timeoutSeconds;

        while ($pending !== [] && ($left = $deadline - microtime(true)) > 0) {
            $read = null;
            $write = array_map(fn (array $p) => $p[0], $pending);
            $except = $write;
            $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - floor($left)) * 1_000_000));

            if ($ready === false || $ready === 0) {
                break;
            }

            foreach ([...$write, ...$except] as $socket) {
                if (! isset($pending[(int) $socket])) {
                    continue;
                }

                [, $port] = $pending[(int) $socket];
                unset($pending[(int) $socket]);
                // A socket that became writable is connected only if it has a peer.
                $results[$port] = stream_socket_get_name($socket, true) === false ? SshUnreachable::REFUSED : null;
                fclose($socket);
            }
        }

        foreach ($pending as [$socket, $port]) {
            $results[$port] = SshUnreachable::TIMEOUT;
            fclose($socket);
        }

        return $results;
    }

    public function hostKey(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        try {
            $key = (new SSH2($host, $port, $timeoutSeconds))->getServerPublicHostKey();
        } catch (Throwable) {
            return null;
        }

        return is_string($key) ? KeyGenerator::fingerprint($key) : null;
    }

    private static function target(string $host): string
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$host}]" : $host;
    }

    /** How a connect failed; PHP may leave the error number and text unset. */
    private static function reason(?int $errno, ?string $errstr): string
    {
        $errno ??= 0;

        return match (true) {
            $errno === 111 || $errno === 10061 => SshUnreachable::REFUSED,
            // PHP reports a connect timeout with errno 0 (or 110 / 10060 from the OS).
            $errno === 110 || $errno === 10060 || $errno === 0 => SshUnreachable::TIMEOUT,
            default => SshUnreachable::classify($errstr ?? ''),
        };
    }
}
