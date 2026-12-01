<?php

declare(strict_types=1);

namespace App\Http\Controllers\Monitoring;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSecurityScan;
use App\Domains\Servers\Services\SecurityScanner;
use App\Domains\Teams\Models\IpRestriction;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Security center: account-level checks for the team and the latest scan of each server. */
class SecurityController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Server::class);

        $team = app(CurrentTeam::class)->get() ?? abort(404);
        /** @var User $user */
        $user = $request->user();
        $members = $team->members()->get(['users.id', 'users.name', 'users.email', 'users.two_factor_confirmed_at']);
        $canSeeMembers = Gate::allows('manageMembers', $team);
        $tokens = PersonalAccessToken::query()->where('team_id', $team->id)->get(['id', 'last_used_at', 'expires_at']);

        $servers = Server::query()->orderBy('name')->get();
        $latest = ServerSecurityScan::query()->with('scannedBy')
            ->whereIn('id', ServerSecurityScan::query()->selectRaw('max(id)')->groupBy('server_id'))
            ->get()->keyBy('server_id');

        return Inertia::render('security/index', [
            'team' => [
                'membersTotal' => $members->count(),
                'membersWithout2fa' => $members->whereNull('two_factor_confirmed_at')->count(),
                // Names only for people who manage members.
                'without2fa' => $canSeeMembers
                    ? $members->whereNull('two_factor_confirmed_at')->map(fn (User $m) => ['name' => $m->name, 'email' => $m->email])->values()->all()
                    : null,
                'youHave2fa' => $user->two_factor_confirmed_at !== null,
                'tokens' => [
                    'total' => $tokens->count(),
                    'neverUsed' => $tokens->whereNull('last_used_at')->count(),
                    'noExpiry' => $tokens->whereNull('expires_at')->count(),
                    'unusedFor90Days' => $tokens->filter(fn (PersonalAccessToken $t) => $t->last_used_at !== null && $t->last_used_at->lt(Date::now()->subDays(90)))->count(),
                ],
                'ipRules' => IpRestriction::query()->count(),
                'teamUlid' => $team->ulid,
            ],
            'servers' => $servers->map(function (Server $s) use ($latest) {
                $scan = $latest->get($s->id);

                return [
                    'ulid' => $s->ulid,
                    'name' => $s->name,
                    'ready' => $s->status === ServerStatus::Ready,
                    'canScan' => Gate::allows('operate', $s),
                    'scan' => $scan === null ? null : [
                        'status' => $scan->status,
                        'score' => $scan->score,
                        'checks' => $scan->checks ?? [],
                        'details' => $scan->details ?? [],
                        'error' => $scan->error,
                        'at' => $scan->created_at->toIso8601String(),
                        'by' => $scan->scannedBy?->name,
                    ],
                ];
            })->values()->all(),
        ]);
    }

    public function scan(Request $request, Server $server, SecurityScanner $scanner, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('operate', $server);

        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['scan' => "{$server->name} must be ready to scan."]);
        }

        /** @var User $user */
        $user = $request->user();
        $scan = $scanner->scan($server, $user);
        $audit->record('server.security_scanned', $server, ['score' => $scan->score, 'status' => $scan->status]);

        Inertia::flash('toast', $scan->status === 'completed'
            ? ['type' => 'success', 'message' => "Scanned {$server->name}".($scan->score !== null ? ": score {$scan->score}/100." : '.')]
            : ['type' => 'error', 'message' => "Scan of {$server->name} failed: {$scan->error}"]);

        return back();
    }
}
