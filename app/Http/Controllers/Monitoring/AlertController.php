<?php

declare(strict_types=1);

namespace App\Http\Controllers\Monitoring;

use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The alert center: the current team's alerts (team scope), plus the header bell summary. */
class AlertController extends Controller
{
    public const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Server::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'open', 'acknowledged', 'resolved', 'all'])],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
        ]);
        $status = $filters['status'] ?? 'active';
        $severity = $filters['severity'] ?? null;

        $page = Alert::query()->with(['server', 'acknowledgedBy', 'resolvedBy'])
            ->when($status === 'active', fn ($q) => $q->whereIn('status', AlertStatus::unresolved()))
            ->when(in_array($status, ['open', 'acknowledged', 'resolved'], true), fn ($q) => $q->where('status', $status))
            ->when($severity !== null, fn ($q) => $q->where('severity', $severity))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $counts = Alert::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();

        return Inertia::render('alerts/index', [
            'alerts' => [
                'data' => collect($page->items())->map(fn (Alert $a) => self::present($a))->values()->all(),
                'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
            ],
            'filters' => ['status' => $status, 'severity' => $severity],
            'counts' => [
                'open' => (int) ($counts[AlertStatus::Open->value] ?? 0),
                'acknowledged' => (int) ($counts[AlertStatus::Acknowledged->value] ?? 0),
                'resolved' => (int) ($counts[AlertStatus::Resolved->value] ?? 0),
            ],
            'canManage' => $team !== null && ($user->hasPermission($team, Permission::ManageServers) || $user->hasPermission($team, Permission::OperateServers)),
        ]);
    }

    /** For the header bell: unresolved count and the five newest unresolved alerts. */
    public function summary(): JsonResponse
    {
        Gate::authorize('viewAny', Server::class);

        $unresolved = Alert::query()->whereIn('status', AlertStatus::unresolved());

        return response()->json([
            'open' => (clone $unresolved)->where('status', AlertStatus::Open)->count(),
            'unresolved' => (clone $unresolved)->count(),
            'items' => $unresolved->with('server')->latest('id')->limit(5)->get()
                ->map(fn (Alert $a) => self::present($a))->values()->all(),
        ]);
    }

    public function acknowledge(Request $request, Alert $alert, AlertManager $alerts): RedirectResponse
    {
        Gate::authorize('operate', $alert->server);
        /** @var User $user */
        $user = $request->user();
        $alerts->acknowledge($alert, $user);

        return back();
    }

    public function resolve(Request $request, Alert $alert, AlertManager $alerts): RedirectResponse
    {
        Gate::authorize('operate', $alert->server);
        /** @var User $user */
        $user = $request->user();
        $alerts->close($alert, $user);

        return back();
    }

    /** @return array<string, mixed> */
    public static function present(Alert $alert): array
    {
        return [
            'ulid' => $alert->ulid,
            'type' => $alert->type,
            'severity' => $alert->severity->value,
            'status' => $alert->status->value,
            'title' => $alert->title,
            'message' => $alert->message,
            'occurrences' => $alert->occurrences,
            'openedAt' => $alert->opened_at->toIso8601String(),
            'lastSeenAt' => $alert->last_seen_at->toIso8601String(),
            'acknowledgedAt' => $alert->acknowledged_at?->toIso8601String(),
            'acknowledgedBy' => $alert->acknowledgedBy?->name,
            'resolvedAt' => $alert->resolved_at?->toIso8601String(),
            'resolvedBy' => $alert->resolved_at !== null ? ($alert->resolvedBy !== null ? $alert->resolvedBy->name : 'Automatically') : null,
            'server' => ['ulid' => $alert->server->ulid, 'name' => $alert->server->name],
        ];
    }
}
