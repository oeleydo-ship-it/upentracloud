<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Models\Domain;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Every domain and SSL certificate across the team's applications. */
class DomainsController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Application::class);

        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();
        $restrictedIds = ($team !== null && $user->isRestrictedToAssignedSites($team))
            ? $user->assignedApplicationIds($team)
            : null;

        $domainsQuery = Domain::query()
            ->with(['application.server'])
            ->orderBy('hostname');
        if ($restrictedIds !== null) {
            $domainsQuery->whereIn('application_id', $restrictedIds);
        }

        $domains = $domainsQuery
            ->get()
            ->map(fn (Domain $domain) => [
                'ulid' => $domain->ulid,
                'hostname' => $domain->hostname,
                'kind' => $domain->kind,
                'isPrimary' => $domain->is_primary,
                'verified' => $domain->verified_at !== null,
                'verifiedAt' => $domain->verified_at?->toIso8601String(),
                'certificateStatus' => $domain->certificate_status,
                'certificateExpiresAt' => $domain->certificate_expires_at?->toIso8601String(),
                'failureReason' => $domain->failure_reason,
                'canManage' => Gate::allows('manageDomains', $domain->application),
                'application' => [
                    'ulid' => $domain->application->ulid,
                    'name' => $domain->application->name,
                ],
                'server' => [
                    'ulid' => $domain->application->server->ulid,
                    'name' => $domain->application->server->name,
                    'ipv4' => $domain->application->server->ipv4,
                ],
            ])
            ->values()
            ->all();

        $applications = Application::query()
            ->with('server')
            ->orderBy('name')
            ->get()
            ->filter(fn (Application $app) => Gate::allows('manageDomains', $app))
            ->map(fn (Application $app) => [
                'ulid' => $app->ulid,
                'name' => $app->name,
                'serverName' => $app->server->name,
                'serverIpv4' => $app->server->ipv4,
            ])
            ->values()
            ->all();

        return Inertia::render('domains/index', [
            'domains' => $domains,
            'applications' => $applications,
        ]);
    }

    public function show(Domain $domain, DnsResolver $resolver): Response
    {
        $domain->loadMissing(['application.server']);
        $app = $domain->application;

        Gate::authorize('view', $app);

        return Inertia::render('domains/show', [
            'domain' => [
                'ulid' => $domain->ulid,
                'hostname' => $domain->hostname,
                'kind' => $domain->kind,
                'isPrimary' => $domain->is_primary,
                'verified' => $domain->verified_at !== null,
                'verifiedAt' => $domain->verified_at?->toIso8601String(),
                'certificateStatus' => $domain->certificate_status,
                'certificateExpiresAt' => $domain->certificate_expires_at?->toIso8601String(),
                'failureReason' => $domain->failure_reason,
                'canManage' => Gate::allows('manageDomains', $app),
                'createdAt' => $domain->created_at?->toIso8601String(),
            ],
            'application' => [
                'ulid' => $app->ulid,
                'name' => $app->name,
                'slug' => $app->slug,
                'forceHttps' => $app->force_https,
                'canUpdate' => Gate::allows('update', $app),
            ],
            'server' => [
                'ulid' => $app->server->ulid,
                'name' => $app->server->name,
                'ipv4' => $app->server->ipv4,
            ],
            'dnsRecords' => $resolver->lookup($domain->hostname),
        ]);
    }
}
