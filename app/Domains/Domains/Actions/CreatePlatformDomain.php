<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Exceptions\DnsException;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Domains\Services\OriginCertificate;
use Illuminate\Validation\ValidationException;

/**
 * The app's free address, {slug}-{6 ulid chars}.{base domain}, with an A record to its
 * server in the Cloudflare zone set under Platform settings (or the env config). Without
 * Cloudflare it's {slug}-{6 chars}.{dashed ip}.sslip.io, which needs no DNS record. Runs inside CreateApplication's transaction; a DNS failure rolls the app back.
 */
final class CreatePlatformDomain
{
    public function __construct(
        private readonly DnsProvider $dns,
        private readonly OriginCertificate $origin,
        private readonly CloudflareConfig $cloudflare,
    ) {}

    /** @throws ValidationException */
    public function handle(Application $app): Domain
    {
        $label = rtrim(substr($app->slug, 0, 56), '-').'-'.strtolower(substr($app->ulid, -6));
        $ipv4 = $app->server->ipv4;
        $useSslip = ! $this->cloudflare->configured()
            && config('domains.sslip') === true
            && $ipv4 !== null
            && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

        $hostname = $useSslip
            ? $label.'.'.str_replace('.', '-', $ipv4).'.sslip.io'
            : $label.'.'.$this->cloudflare->baseDomain();

        // Behind Cloudflare, HTTPS comes from Cloudflare's edge and the origin certificate,
        // so the address never needs a Let's Encrypt certificate of its own.
        $proxied = ! $useSslip && $this->origin->enabled();
        $domain = new Domain([
            'team_id' => $app->team_id,
            'application_id' => $app->id,
            'hostname' => $hostname,
            'kind' => 'platform',
            'is_primary' => ! $app->domains()->where('is_primary', true)->exists(),
            'verified_at' => now(),
            'certificate_status' => $proxied ? 'cloudflare' : 'none',
        ]);
        $domain->save();

        if ($useSslip) {
            return $domain;
        }

        try {
            $this->dns->upsertA($hostname, (string) $app->server->ipv4, $proxied);
        } catch (DnsException $e) {
            throw ValidationException::withMessages(['name' => "Couldn't create the app's address. {$e->getMessage()}"]);
        }

        return $domain;
    }
}
