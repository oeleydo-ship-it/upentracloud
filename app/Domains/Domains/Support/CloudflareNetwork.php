<?php

declare(strict_types=1);

namespace App\Domains\Domains\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Cloudflare's published proxy ranges (https://www.cloudflare.com/ips/). A hostname
 * whose A records all fall in them is proxied through Cloudflare (orange cloud), so DNS
 * shows Cloudflare's edge, not the origin server.
 */
final class CloudflareNetwork
{
    /** @var list<string> */
    public const IPV4 = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    /** @var list<string> */
    public const IPV6 = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public static function contains(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, [...self::IPV4, ...self::IPV6]);
    }

    /** @param  list<string>  $ips  a hostname's A (or AAAA) records */
    public static function proxies(array $ips): bool
    {
        return $ips !== [] && array_all($ips, fn (string $ip) => self::contains($ip));
    }

    /**
     * nginx http-level config: requests arriving from Cloudflare take the visitor's address
     * from CF-Connecting-IP, so apps and logs see real visitor IPs. Requests from anywhere
     * else keep their own address (the header can't be spoofed around Cloudflare).
     */
    public static function nginxRealIpConfig(): string
    {
        $config = "# Managed by Upentra: visitors' real IPs behind Cloudflare's proxy.\n";
        foreach ([...self::IPV4, ...self::IPV6] as $range) {
            $config .= "set_real_ip_from {$range};\n";
        }

        return $config."real_ip_header CF-Connecting-IP;\n";
    }
}
