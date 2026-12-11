<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Support\CloudflareNetwork;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Proves a domain proxied through Cloudflare reaches the app's server, since its A
 * records show Cloudflare's edge rather than the server. Either:
 *  - a TXT record `_upentra-challenge.{host}` = `upentra-verify={token}`, or
 *  - the token, served by the server on port 80 for the hostname, comes back through
 *    Cloudflare at http://{host}/.well-known/acme-challenge/upentra-{token}.
 */
final class ProxiedOwnershipCheck
{
    public const TXT_PREFIX = '_upentra-challenge.';

    public const TXT_VALUE_PREFIX = 'upentra-verify=';

    public function __construct(
        private readonly DnsResolver $resolver,
        private readonly SshService $ssh,
        private readonly ScriptRenderer $scripts,
    ) {}

    /** The domain's token, created on first use and kept so a TXT record added later still matches. */
    public static function token(Domain $domain): string
    {
        if ($domain->verification_token === null || $domain->verification_token === '') {
            $domain->forceFill(['verification_token' => Str::lower(Str::random(32))])->save();
        }

        return (string) $domain->verification_token;
    }

    /** @return array{name: string, value: string}|null */
    public static function txtRecord(Domain $domain): ?array
    {
        return $domain->verification_token === null || $domain->verification_token === ''
            ? null
            : ['name' => self::TXT_PREFIX.$domain->hostname, 'value' => self::TXT_VALUE_PREFIX.$domain->verification_token];
    }

    /** @param  list<string>  $edgeIps  the Cloudflare addresses the hostname resolved to */
    public function passes(Domain $domain, array $edgeIps): bool
    {
        $token = self::token($domain);

        return $this->txtMatches($domain->hostname, $token) || $this->httpMatches($domain, $token, $edgeIps);
    }

    private function txtMatches(string $hostname, string $token): bool
    {
        $records = $this->resolver->lookup(self::TXT_PREFIX.$hostname)['TXT'];

        return in_array(self::TXT_VALUE_PREFIX.$token, array_map(trim(...), $records), true);
    }

    /** @param  list<string>  $edgeIps */
    private function httpMatches(Domain $domain, string $token, array $edgeIps): bool
    {
        $host = $domain->hostname;
        $edge = array_values(array_filter($edgeIps, CloudflareNetwork::contains(...)))[0] ?? null;

        if ($edge === null || preg_match(NginxSite::HOSTNAME, $host) !== 1 || preg_match('/^[a-z0-9]{16,64}$/', $token) !== 1) {
            return false;
        }

        $server = $domain->application->server;

        try {
            $installed = $this->ssh->runScript($server, $this->scripts->render('domains.install-challenge', ['hostname' => $host, 'token' => $token]), timeout: 60);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        try {
            return $installed->successful() && $this->fetch($host, $token, $edge);
        } finally {
            try {
                $this->ssh->runScript($server, $this->scripts->render('domains.remove-challenge', ['hostname' => $host, 'token' => $token]), timeout: 60);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Fetches the token through Cloudflare. The connection is pinned to the Cloudflare
     * address DNS returned (no second lookup that could point somewhere else), and the
     * only redirect followed is Cloudflare's own upgrade to https on the same URL.
     */
    private function fetch(string $host, string $token, string $edge): bool
    {
        $path = "/.well-known/acme-challenge/upentra-{$token}";
        $client = Http::timeout(10)->withoutRedirecting()->withOptions(['curl' => [
            CURLOPT_RESOLVE => ["{$host}:80:{$edge}", "{$host}:443:{$edge}"],
        ]]);

        try {
            $response = $client->get("http://{$host}{$path}");

            if ($response->redirect() && $response->header('Location') === "https://{$host}{$path}") {
                $response = $client->get("https://{$host}{$path}");
            }
        } catch (Throwable) {
            return false;
        }

        return $response->successful() && trim($response->body()) === $token;
    }
}
