<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Platform\Directory\Page;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Team-scoped activity log for Owners and Admins. Never includes platform-level or other teams' entries. */
class AuditLogController extends Controller
{
    public function index(Request $request, Team $team): Response
    {
        Gate::authorize('manageMembers', $team);

        $q = Page::search($request);

        $query = AuditLog::query()
            ->where('team_id', $team->id)
            ->with('user')
            ->latest('id');

        if ($q !== null) {
            $like = Page::like($q);
            $query->where(function ($sub) use ($like): void {
                $sub->where('action', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $like)->orWhere('name', 'like', $like));
            });
        }

        $logs = Page::paginate($query, fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'actor' => $log->user !== null ? ['name' => $log->user->name, 'email' => $log->user->email] : null,
            'subjectType' => $log->subject_type !== null ? class_basename($log->subject_type) : null,
            'subjectId' => $log->subject_id,
            'ip' => $log->ip,
            'createdAt' => $log->created_at->toIso8601String(),
        ]);

        return Inertia::render('teams/audit-logs', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'logs' => $logs,
            'filters' => ['q' => $q],
        ]);
    }
}
