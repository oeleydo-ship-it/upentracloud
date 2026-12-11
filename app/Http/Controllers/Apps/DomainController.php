<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\UpdateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Domains\Actions\AddDomain;
use App\Domains\Domains\Actions\RemoveDomain;
use App\Domains\Domains\Actions\SetPreviewUrl;
use App\Domains\Domains\Actions\SetPrimaryDomain;
use App\Domains\Domains\Actions\VerifyDomain;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Support\CloudflareNetwork;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Throwable;

class DomainController extends Controller
{
    public function store(Request $request, Application $app, AddDomain $addDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);
        $validated = $request->validate(['hostname' => ['required', 'string', 'max:260']]);

        $domain = $addDomain->handle($app, $validated['hostname']);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} added. Point its A record at the server, then verify."]);

        return back();
    }

    public function verify(Application $app, Domain $domain, VerifyDomain $verifyDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $verifyDomain->handle($domain);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} is verified."]);

        return back();
    }

    /**
     * Queues (or retries) Let's Encrypt SSL certificate issuance for a verified domain.
     */
    public function issueSsl(Application $app, Domain $domain, VerifyDomain $verifyDomain, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        if ($domain->verified_at === null) {
            $verifyDomain->handle($domain);
            $domain->refresh();
        }

        $domain->forceFill([
            'certificate_status' => 'pending',
            'failure_reason' => null,
        ])->save();

        IssueCertificate::dispatch($domain->id);
        $audit->record('domain.ssl_requested', $domain, ['hostname' => $domain->hostname]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "SSL certificate issuance queued for {$domain->hostname}.",
        ]);

        return back();
    }

    /**
     * Checks live DNS resolution (A, AAAA, CNAME, TXT, NS), port 80/443, and HTTP/HTTPS reachability.
     */
    public function testConnection(Application $app, Domain $domain, DnsResolver $resolver): JsonResponse
    {
        Gate::authorize('view', $app);

        $serverIp = $app->server->ipv4;
        $records = $resolver->lookup($domain->hostname);
        $dnsResolvedIp = $records['A'][0] ?? null;

        if ($dnsResolvedIp === null && ! app()->runningUnitTests()) {
            $resolvedIp = gethostbyname($domain->hostname);
            $dnsResolvedIp = $resolvedIp !== $domain->hostname ? $resolvedIp : null;
        }

        $matchesServer = $serverIp !== null && (
            in_array($serverIp, $records['A'], true)
            || ($dnsResolvedIp !== null && $dnsResolvedIp === $serverIp)
        );

        [$httpStatus, $httpLatencyMs] = $this->probeHttp("http://{$domain->hostname}", verifySsl: false);
        [$httpsStatus, $httpsLatencyMs] = $this->probeHttp("https://{$domain->hostname}", verifySsl: true);

        if (app()->runningUnitTests()) {
            $port80Open = $httpStatus !== null;
            $port443Open = $httpsStatus !== null;
        } else {
            $probeHost = $dnsResolvedIp ?? $domain->hostname;
            $port80Open = $this->isPortOpen($probeHost, 80);
            $port443Open = $this->isPortOpen($probeHost, 443);
        }

        return response()->json([
            'dnsResolvedIp' => $dnsResolvedIp,
            'serverIp' => $serverIp,
            'matchesServer' => $matchesServer,
            'behindCloudflare' => CloudflareNetwork::proxies($records['A']),
            'records' => $records,
            'httpStatus' => $httpStatus,
            'httpLatencyMs' => $httpLatencyMs,
            'httpsStatus' => $httpsStatus,
            'httpsLatencyMs' => $httpsLatencyMs,
            'port80Open' => $port80Open,
            'port443Open' => $port443Open,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }

    public function setPrimary(Application $app, Domain $domain, SetPrimaryDomain $setPrimaryDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $setPrimaryDomain->handle($domain);
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "{$domain->hostname} is now the primary domain for {$app->name}.",
        ]);

        return back();
    }

    public function toggleForceHttps(Request $request, Application $app, Domain $domain, UpdateApplication $updateApplication): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $validated = $request->validate([
            'force_https' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $validated['force_https'];
        $reloadedLive = $updateApplication->handle($app, ['force_https' => $enabled]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => ($enabled ? 'Force HTTPS enabled' : 'Force HTTPS disabled')
                .($reloadedLive ? " and applied live on {$app->server->name}." : '.'),
        ]);

        return back();
    }

    /** "Disable Upentra Preview URL": the free platform address on or off. */
    public function previewUrl(Request $request, Application $app, SetPreviewUrl $setPreviewUrl): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);
        $validated = $request->validate(['disabled' => ['required', 'boolean']]);

        $disabled = (bool) $validated['disabled'];
        $setPreviewUrl->handle($app, $disabled);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $disabled
                ? 'The Upentra preview URL is off. The app now answers only on your own domain.'
                : 'The Upentra preview URL is back on.',
        ]);

        return back();
    }

    public function destroy(Request $request, Application $app, Domain $domain, RemoveDomain $removeDomain): RedirectResponse
    {
        Gate::authorize('manageDomains', $app);

        $removeDomain->handle($domain);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$domain->hostname} removed."]);

        if ($request->boolean('redirect_to_index') || str_contains((string) $request->header('Referer'), "/domains/{$domain->ulid}")) {
            return redirect()->route('domains.index');
        }

        return back();
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function probeHttp(string $url, bool $verifySsl): array
    {
        $start = hrtime(true);

        try {
            $client = Http::timeout(5);
            if (! $verifySsl) {
                $client = $client->withoutVerifying();
            }

            $status = $client->get($url)->status();
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);

            return [$status, $latencyMs];
        } catch (Throwable) {
            return [null, null];
        }
    }

    private function isPortOpen(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errno, $errstr, 2);

        if (! is_resource($socket)) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
