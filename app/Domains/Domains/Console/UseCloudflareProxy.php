<?php

declare(strict_types=1);

namespace App\Domains\Domains\Console;

use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Exceptions\DnsException;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Domains\Services\OriginCertificate;
use App\Domains\Domains\Services\SiteRefresher;
use Illuminate\Console\Command;
use Throwable;

/**
 * One-time switch (safe to re-run): gets the Cloudflare origin certificate if there isn't
 * one, then moves every free address behind the Cloudflare proxy and refreshes its site
 * so the server presents the origin certificate. Old Let's Encrypt certificates for free
 * addresses are left to expire; they're no longer used or renewed by Upentra.
 */
final class UseCloudflareProxy extends Command
{
    protected $signature = 'domains:use-cloudflare-proxy';

    protected $description = 'Serve free app addresses through the Cloudflare proxy with an origin certificate';

    public function handle(OriginCertificate $origin, DnsProvider $dns, SiteRefresher $site, CloudflareConfig $cloudflare): int
    {
        if (! $cloudflare->proxied()) {
            $this->error('The Cloudflare proxy is off. Turn it on first (Super Admin → Platform settings, or CLOUDFLARE_PROXY).');

            return self::FAILURE;
        }

        try {
            if ($origin->current() === null) {
                $origin->issue();
                $this->info('Got a Cloudflare origin certificate and set the zone to Full (strict).');
            }
        } catch (DnsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $moved = 0;
        $failed = 0;
        $domains = Domain::withoutTeamScope()->with('application.server')
            ->where('kind', 'platform')->where('certificate_status', '!=', 'cloudflare')->get();

        foreach ($domains as $domain) {
            $app = $domain->application;

            // sslip.io addresses aren't in the zone.
            if (! str_ends_with($domain->hostname, '.'.$cloudflare->baseDomain())) {
                continue;
            }

            try {
                $dns->upsertA($domain->hostname, (string) $app->server->ipv4, proxied: true);
                $domain->forceFill(['certificate_status' => 'cloudflare', 'failure_reason' => null])->save();
                $site->refresh($app);
                $moved++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->warn("{$domain->hostname}: {$e->getMessage()}");
            }
        }

        $this->info($moved === 1 ? '1 free address moved behind Cloudflare.' : "{$moved} free addresses moved behind Cloudflare.");

        if ($failed > 0) {
            $this->warn("{$failed} couldn't be moved. Run this again to retry them.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
