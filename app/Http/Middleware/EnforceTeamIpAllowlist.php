<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Teams\Models\IpRestriction;
use App\Domains\Teams\Tenancy\CurrentTeam;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the current team has one or more IP allowlist rules, only requests from
 * matching IPs/CIDRs are permitted for team-scoped dashboard and API routes.
 */
class EnforceTeamIpAllowlist
{
    public function __construct(
        private readonly CurrentTeam $currentTeam,
        private readonly SecurityEventRecorder $security,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null || $request->is('admin/*', 'webhooks/*', 'byo/*', 'api/agent/*')) {
            return $next($request);
        }

        $team = $this->currentTeam->get();
        if ($team === null) {
            return $next($request);
        }

        $allowed = IpRestriction::withoutTeamScope()
            ->where('team_id', $team->id)
            ->pluck('ip_or_cidr')
            ->all();

        if ($allowed === []) {
            return $next($request);
        }

        $clientIp = (string) $request->ip();
        if (! IpUtils::checkIp($clientIp, $allowed)) {
            $this->security->record('team.ip_blocked', $request->user(), [
                'team_ulid' => $team->ulid,
                'ip' => $clientIp,
                'path' => $request->path(),
            ]);

            abort(403, 'Your IP address is not on this team\'s allowlist.');
        }

        return $next($request);
    }
}
