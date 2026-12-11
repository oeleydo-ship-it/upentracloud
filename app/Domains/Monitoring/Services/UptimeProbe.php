<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Performs a real HTTP/HTTPS liveness probe for a domain.
 *
 * Designed to avoid false-positive "Down" results in production:
 * - Resolves A records via DnsResolver (with gethostbyname fallback outside tests)
 *   and rejects private/reserved IPs to prevent SSRF.
 * - Forces IPv4 when pinning an A record via CURLOPT_RESOLVE.
 * - Uses browser-compatible headers so WAF/Cloudflare proxies don't tarpit the probe.
 * - Retries across alternate IPs and falls back from GET to HEAD on timeout (for heavy
 *   CMS/SSR pages), and falls back to the alternate scheme when a domain has no
 *   recorded certificate yet (e.g. wildcard/proxy HTTPS).
 */
final class UptimeProbe
{
    public const TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 6;

    /**
     * @return array{
     *   up: bool,
     *   statusCode: int|null,
     *   responseMs: int|null,
     *   error: string|null,
     *   resolvedIp: string|null,
     *   protocol: string|null,
     *   url: string|null,
     *   method: string|null
     * }
     */
    public function probe(Domain $domain, DnsResolver $dns): array
    {
        $host = $domain->hostname;
        $ips = $dns->aRecords($host);

        if ($ips === [] && ! app()->runningUnitTests()) {
            $fallbackIp = @gethostbyname($host);
            if (is_string($fallbackIp) && $fallbackIp !== $host && filter_var($fallbackIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ips = [$fallbackIp];
            }
        }

        if ($ips === []) {
            return $this->result(false, null, null, "{$host} doesn't resolve to an address.");
        }

        $publicIps = [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return $this->result(false, null, null, "{$host} points to a private or reserved address.");
            }
            $publicIps[] = $ip;
        }

        $hasCert = in_array($domain->certificate_status, ['issued', 'cloudflare'], true);
        $path = '/'.ltrim((string) ($domain->application->health_check_path ?? '/'), '/');

        // Primary scheme matches certificate status. If no cert is recorded on the domain,
        // we still try https as a fallback in case Cloudflare / wildcard TLS is serving it.
        $schemes = $hasCert ? ['https'] : ['http', 'https'];

        // Build candidate attempts: primary scheme across up to 2 IPs, then HEAD on timeout,
        // then fallback scheme (only when no cert was recorded).
        $lastError = null;
        $lastIp = $publicIps[0];
        $lastScheme = $schemes[0];
        $lastUrl = "{$lastScheme}://{$host}{$path}";

        foreach ($schemes as $schemeIndex => $scheme) {
            $port = $scheme === 'https' ? 443 : 80;
            $url = "{$scheme}://{$host}{$path}";
            $ipsToTry = array_slice($publicIps, 0, $schemeIndex === 0 ? 2 : 1);

            foreach ($ipsToTry as $ip) {
                $attempt = $this->request('GET', $url, $host, $port, $ip);

                if ($attempt['connected']) {
                    return $this->result(
                        $attempt['up'],
                        $attempt['statusCode'],
                        $attempt['responseMs'],
                        $attempt['error'],
                        $ip,
                        $scheme,
                        $url,
                        'GET',
                    );
                }

                $lastError = $attempt['error'];
                $lastIp = $ip;
                $lastScheme = $scheme;
                $lastUrl = $url;

                // If GET timed out (e.g. slow/large homepage body), try a lightweight HEAD
                // request before declaring this IP unreachable.
                if ($attempt['timedOut']) {
                    $head = $this->request('HEAD', $url, $host, $port, $ip);
                    if ($head['connected']) {
                        return $this->result(
                            $head['up'],
                            $head['statusCode'],
                            $head['responseMs'],
                            $head['error'],
                            $ip,
                            $scheme,
                            $url,
                            'HEAD',
                        );
                    }
                }
            }
        }

        return $this->result(false, null, null, $lastError ?? "Couldn't connect.", $lastIp, $lastScheme, $lastUrl, 'GET');
    }

    /**
     * @return array{connected: bool, up: bool, statusCode: int|null, responseMs: int|null, error: string|null, timedOut: bool}
     */
    private function request(string $method, string $url, string $host, int $port, string $ip): array
    {
        $started = hrtime(true);

        try {
            $curlOptions = [
                CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"],
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            ];

            $client = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.5',
                    'Cache-Control' => 'no-cache',
                ])
                ->withUserAgent('Mozilla/5.0 (compatible; UpentraUptime/2.0; +https://upentra.com)')
                ->withOptions(['curl' => $curlOptions]);

            $response = $method === 'HEAD'
                ? $client->head($url)
                : $client->get($url);
        } catch (ConnectionException $e) {
            $message = $e->getMessage();

            return [
                'connected' => false,
                'up' => false,
                'statusCode' => null,
                'responseMs' => null,
                'error' => self::connectionError($message),
                'timedOut' => preg_match('/timed? ?out|error 28\b/i', $message) === 1,
            ];
        }

        $ms = (int) round((hrtime(true) - $started) / 1_000_000);
        $code = $response->status();
        $up = $code < 500;

        return [
            'connected' => true,
            'up' => $up,
            'statusCode' => $code,
            'responseMs' => $ms,
            'error' => $up ? null : "Returned HTTP {$code}.",
            'timedOut' => false,
        ];
    }

    public static function connectionError(string $message): string
    {
        return match (true) {
            preg_match('/timed? ?out|error 28\b/i', $message) === 1 => 'No answer within '.self::TIMEOUT.' seconds.',
            preg_match('/SSL|certificate|TLS|error (35|51|58|60)\b/i', $message) === 1 => 'Certificate or TLS error.',
            preg_match('/refused|error 7\b/i', $message) === 1 => 'The connection was refused.',
            default => "Couldn't connect.",
        };
    }

    /**
     * @return array{
     *   up: bool,
     *   statusCode: int|null,
     *   responseMs: int|null,
     *   error: string|null,
     *   resolvedIp: string|null,
     *   protocol: string|null,
     *   url: string|null,
     *   method: string|null
     * }
     */
    private function result(
        bool $up,
        ?int $statusCode,
        ?int $responseMs,
        ?string $error,
        ?string $resolvedIp = null,
        ?string $protocol = null,
        ?string $url = null,
        ?string $method = null,
    ): array {
        return [
            'up' => $up,
            'statusCode' => $statusCode,
            'responseMs' => $responseMs,
            'error' => $error,
            'resolvedIp' => $resolvedIp,
            'protocol' => $protocol,
            'url' => $url,
            'method' => $method,
        ];
    }
}
