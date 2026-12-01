<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Exceptions\DnsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Checks a Cloudflare API token against the zone that holds the free-address base
 * domain: the zone exists, holds the base domain, and the token can read its DNS records.
 * Finds the zone ID from the domain when none is given.
 */
final class CloudflareConnection
{
    /**
     * @return array{zone_id: string, zone_name: string, warnings: list<string>}
     *
     * @throws DnsException with a message fit to show the super admin
     */
    public function check(string $token, string $baseDomain, ?string $zoneId, bool $proxied): array
    {
        $baseDomain = strtolower(trim($baseDomain, ". \t\n\r"));
        $zone = $zoneId !== null && $zoneId !== ''
            ? $this->get($token, "/zones/{$zoneId}")->json('result')
            : $this->findZone($token, $baseDomain);

        $name = is_array($zone) && is_string($zone['name'] ?? null) ? strtolower($zone['name']) : null;
        $id = is_array($zone) && is_string($zone['id'] ?? null) ? $zone['id'] : null;

        if ($name === null || $id === null) {
            throw new DnsException("Cloudflare has no zone for {$baseDomain} that this token can see. Add the domain to Cloudflare, or give the token access to its zone.");
        }

        if ($baseDomain !== $name && ! str_ends_with($baseDomain, ".{$name}")) {
            throw new DnsException("{$baseDomain} isn't in the Cloudflare zone {$name}.");
        }

        // Proves the token can read (and with Zone.DNS Edit, write) the zone's records.
        $this->get($token, "/zones/{$id}/dns_records", ['per_page' => 1]);

        $warnings = [];
        if ($proxied && $baseDomain !== $name) {
            $warnings[] = "Cloudflare's free Universal SSL covers {$name} and *.{$name} only. Proxied addresses under {$baseDomain} need Advanced Certificate Manager, or turn the proxy off to use Let's Encrypt.";
        }

        return ['zone_id' => $id, 'zone_name' => $name, 'warnings' => $warnings];
    }

    /** @return array<string, mixed>|null the zone of the domain or its nearest parent */
    private function findZone(string $token, string $domain): ?array
    {
        $labels = explode('.', $domain);

        while (count($labels) >= 2) {
            $zone = $this->get($token, '/zones', ['name' => implode('.', $labels)])->json('result.0');

            if (is_array($zone)) {
                return $zone;
            }

            array_shift($labels);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws DnsException
     */
    private function get(string $token, string $path, array $query = []): Response
    {
        try {
            $response = Http::baseUrl('https://api.cloudflare.com/client/v4')->withToken($token)
                ->acceptJson()->timeout(15)->connectTimeout(5)->get($path, $query);
        } catch (ConnectionException) {
            throw new DnsException("Couldn't reach Cloudflare. Try again in a minute.");
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new DnsException('Cloudflare rejected the API token. Check it has Zone → DNS → Edit for this zone.');
        }

        if (! $response->successful() || $response->json('success') !== true) {
            $error = $response->json('errors.0.message');

            throw new DnsException('Cloudflare refused the request'.(is_string($error) ? ": {$error}" : '.'));
        }

        return $response;
    }
}
