<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Contracts\SshService;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Disconnects a domain: removes it from nginx, then deletes its certificate (and, for the
 * free address when an app is deleted, its A record). Server clean-up is best-effort.
 */
final class RemoveDomain
{
    public function __construct(
        private readonly SiteRefresher $site,
        private readonly DnsProvider $dns,
        private readonly SshService $ssh,
        private readonly ScriptRenderer $scripts,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException when removing the free address of a live app */
    public function handle(Domain $domain, bool $appDeleted = false): void
    {
        if ($domain->kind === 'platform' && ! $appDeleted) {
            throw ValidationException::withMessages(['hostname' => "The free address can't be removed."]);
        }

        $app = $domain->application;

        // With "Disable Upentra Preview URL" on, the custom domain is the app's only public
        // address: removing it would take the site offline (or silently re-expose the free
        // address the customer chose to hide). The customer turns the toggle off first.
        if ($domain->kind === 'custom' && ! $appDeleted && $app->preview_url_disabled) {
            if (PreviewUrl::liveCustomDomain($app)?->is($domain)) {
                throw ValidationException::withMessages(['hostname' => "Turn off \"Disable Upentra Preview URL\" before removing {$domain->hostname}: it's the only address this app answers on."]);
            }

            // Not serving yet (no HTTPS or not verified), so the free address is still live:
            // drop the flag so a later domain doesn't hide it without being asked.
            $app->forceFill(['preview_url_disabled' => false])->save();
        }

        $wasPrimary = $domain->is_primary;
        $domain->delete();
        $this->audit->record('domain.removed', $app, ['hostname' => $domain->hostname]);

        if ($wasPrimary && ! $appDeleted) {
            Domain::withoutTeamScope()
                ->where('application_id', $app->id)
                ->orderByRaw("CASE WHEN kind = 'platform' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first()
                ?->forceFill(['is_primary' => true])
                ->save();
        }

        try {
            if ($domain->kind === 'platform' && ! CloudflareConfig::isSslip($domain->hostname)) {
                $this->dns->delete($domain->hostname);
            }

            if (! $appDeleted) {
                $this->site->refresh($app);
            }

            // A deleted app's certificates go with its site (RemoveAppFromServer), never before:
            // a site left pointing at a deleted certificate makes `nginx -t` fail for every app
            // on the server. The script also keeps a certificate an enabled site still uses.
            if ($domain->certificate_status !== 'none' && ! $appDeleted) {
                $this->ssh->runScript($app->server, $this->scripts->render('domains.remove-certificate', ['hostname' => $domain->hostname]), timeout: 120);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
