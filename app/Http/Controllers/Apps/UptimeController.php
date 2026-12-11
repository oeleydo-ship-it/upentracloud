<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Monitoring\Jobs\CheckDomainUptime;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Monitoring\Services\UptimeProbe;
use App\Domains\Monitoring\Services\UptimeReport;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class UptimeController extends Controller
{
    /**
     * Runs a real-time HTTP/HTTPS liveness check for every verified domain of the app,
     * records the results, resolves stale downtime alerts if live, and returns the
     * updated uptime report plus live probe diagnostics.
     */
    public function check(
        Application $app,
        DnsResolver $dns,
        AlertManager $alerts,
        UptimeProbe $probe,
        UptimeReport $report,
    ): JsonResponse {
        Gate::authorize('view', $app);

        $domains = PreviewUrl::served(Domain::withoutGlobalScopes(), $app)
            ->where('application_id', $app->id)
            ->whereNotNull('verified_at')
            ->orderByRaw("kind = 'platform' desc")
            ->orderBy('id')
            ->get();

        $results = [];
        foreach ($domains as $domain) {
            $results[] = CheckDomainUptime::checkNow($domain, $dns, $alerts, $probe);
        }

        return response()->json([
            'uptime' => $report->full($app->fresh() ?? $app),
            'results' => $results,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }
}
