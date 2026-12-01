<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Domains\Contracts\DnsResolver;

/**
 * The panel sends signed requests to customer-supplied storage endpoints. Only https
 * endpoints whose host resolves to public addresses are allowed, so a destination can't be
 * used to reach the panel's private network.
 */
final class EndpointGuard
{
    public function __construct(private readonly DnsResolver $dns) {}

    /** A reason the URL is not allowed, or null when it is. */
    public function problem(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return 'The endpoint must be an https URL.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The endpoint must not contain credentials.';
        }

        $host = $parts['host'];
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->dns->aRecords($host);

        if ($ips === []) {
            return "The endpoint host {$host} doesn't resolve.";
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return "The endpoint host {$host} points to a private or reserved address.";
            }
        }

        return null;
    }
}
