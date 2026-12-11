<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\ProxiedOwnershipCheck;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Domains\Support\CloudflareNetwork;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Checks a custom domain's A record points at the app's server, then adds it to the
 * nginx site. (Certificates are requested once the domain serves traffic.) A domain
 * proxied through Cloudflare resolves to Cloudflare's edge instead, so its ownership is
 * checked through the proxy (or a TXT record) by ProxiedOwnershipCheck.
 */
final class VerifyDomain
{
    /** @var list<callable(Domain): void> run after a domain is verified (certificate request) */
    private array $afterVerified = [];

    public function __construct(
        private readonly DnsResolver $resolver,
        private readonly SiteRefresher $site,
        private readonly AuditLogger $audit,
        private readonly ProxiedOwnershipCheck $proxied,
    ) {}

    /** @param  callable(Domain): void  $callback */
    public function afterVerified(callable $callback): void
    {
        $this->afterVerified[] = $callback;
    }

    /** @throws ValidationException when the A record doesn't point at the server */
    public function handle(Domain $domain): void
    {
        $app = $domain->application;
        $ip = (string) $app->server->ipv4;
        $records = $this->resolver->aRecords($domain->hostname);

        $behindCloudflare = false;

        if (! in_array($ip, $records, true)) {
            if (! CloudflareNetwork::proxies($records)) {
                $found = $records === [] ? "doesn't have an A record yet" : 'points to '.implode(', ', $records);

                $this->fail($domain, "{$domain->hostname} {$found}. Add an A record for {$domain->hostname} pointing to {$ip}, then verify again.", false);
            }

            if (! $this->proxied->passes($domain, $records)) {
                $txt = ProxiedOwnershipCheck::txtRecord($domain) ?? ['name' => '', 'value' => ''];

                $this->fail($domain, "{$domain->hostname} is proxied through Cloudflare, so its DNS shows Cloudflare instead of your server. "
                    ."Upentra couldn't reach your server through it: in Cloudflare, check the A record for {$domain->hostname} points to {$ip} "
                    ."and that port 80 on the server is open. Or add a TXT record {$txt['name']} with the value {$txt['value']}, then verify again.", true);
            }

            $behindCloudflare = true;
        }

        $domain->forceFill(['verified_at' => now(), 'failure_reason' => null, 'behind_cloudflare' => $behindCloudflare])->save();
        $this->audit->record('domain.verified', $app, ['hostname' => $domain->hostname]);

        try {
            $this->site->refresh($app);
        } catch (Throwable $e) {
            report($e);
            $domain->forceFill(['failure_reason' => "Verified, but the server couldn't be updated yet. It will pick the domain up on the next deploy."])->save();

            return;
        }

        foreach ($this->afterVerified as $callback) {
            $callback($domain);
        }
    }

    /** @throws ValidationException */
    private function fail(Domain $domain, string $message, bool $behindCloudflare): never
    {
        $domain->forceFill(['failure_reason' => $message, 'behind_cloudflare' => $behindCloudflare])->save();

        throw ValidationException::withMessages(['hostname' => $message]);
    }
}
