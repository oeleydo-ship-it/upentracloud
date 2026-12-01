<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Models\Server;
use Throwable;

/**
 * Keeps free addresses' A records pointed at the app's current server, after the app
 * moves to another server or its server gets a new IP. sslip.io addresses carry the IP in
 * their name, so they have no record to update. Best-effort: a failure is reported.
 */
final class PlatformDnsRecords
{
    public function __construct(private readonly DnsProvider $dns) {}

    public function syncServer(Server $server): void
    {
        Application::withoutTeamScope()->where('server_id', $server->id)->with('server')
            ->each(fn (Application $app) => $this->sync($app));
    }

    public function sync(Application $app): void
    {
        $ipv4 = $app->server?->ipv4;

        if ($ipv4 === null || $ipv4 === '') {
            return;
        }

        $domains = Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'platform')->get();

        foreach ($domains as $domain) {
            if (CloudflareConfig::isSslip($domain->hostname)) {
                continue;
            }

            try {
                $this->dns->upsertA($domain->hostname, $ipv4, $domain->certificate_status === 'cloudflare');
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
