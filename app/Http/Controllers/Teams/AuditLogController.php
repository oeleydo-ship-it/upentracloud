<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Platform\Directory\Page;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Team-scoped activity log for Owners and Admins, with filters and CSV export. Never
 * includes platform-level or other teams' entries.
 */
class AuditLogController extends Controller
{
    public const EXPORT_LIMIT = 10000;

    public function index(Request $request, Team $team): Response
    {
        Gate::authorize('manageMembers', $team);

        $filters = $this->filters($request);
        $logs = Page::paginate($this->query($team, $filters)->with('user'), fn (AuditLog $log): array => self::row($log));

        return Inertia::render('teams/audit-logs', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'logs' => $logs,
            'filters' => $filters,
            // The team's own action groups ("server", "deployment", …), for the filter menu.
            'actionGroups' => AuditLog::query()->where('team_id', $team->id)->distinct()->pluck('action')
                ->map(fn (string $a) => explode('.', $a)[0])->unique()->sort()->values()->all(),
            'members' => $team->members()->orderBy('name')->get(['users.id', 'users.name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
        ]);
    }

    public function export(Request $request, Team $team): StreamedResponse
    {
        Gate::authorize('manageMembers', $team);

        $query = $this->query($team, $this->filters($request))->with('user')->limit(self::EXPORT_LIMIT);
        $name = 'activity-'.str($team->name)->slug().'-'.Date::now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['time_utc', 'action', 'member', 'member_email', 'subject', 'subject_id', 'ip', 'changes'], escape: '');
            foreach ($query->get() as $log) {
                fputcsv($out, array_map(self::safeCell(...), [
                    $log->created_at->utc()->toDateTimeString(),
                    $log->action,
                    $log->user?->name ?? 'System',
                    $log->user?->email ?? '',
                    $log->subject_type !== null ? class_basename($log->subject_type) : '',
                    (string) ($log->subject_id ?? ''),
                    $log->ip ?? '',
                    $log->changes !== null ? (string) json_encode($log->changes) : '',
                ]), escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{q: string|null, action: string|null, member: int|null, from: string|null, to: string|null} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'action' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'member' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return [
            'q' => Page::search($request),
            'action' => $data['action'] ?? null,
            'member' => isset($data['member']) ? (int) $data['member'] : null,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
        ];
    }

    /**
     * @param  array{q: string|null, action: string|null, member: int|null, from: string|null, to: string|null}  $f
     * @return Builder<AuditLog>
     */
    private function query(Team $team, array $f): Builder
    {
        return AuditLog::query()
            ->where('team_id', $team->id)
            ->when($f['action'] !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('action', $f['action'])->orWhere('action', 'like', Page::prefix($f['action'].'.'))))
            ->when($f['member'] !== null, fn (Builder $q) => $q->where('user_id', $f['member']))
            ->when($f['from'] !== null, fn (Builder $q) => $q->where('created_at', '>=', Date::parse((string) $f['from'])->startOfDay()))
            ->when($f['to'] !== null, fn (Builder $q) => $q->where('created_at', '<=', Date::parse((string) $f['to'])->endOfDay()))
            ->when($f['q'] !== null, fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->where('action', 'like', Page::like((string) $f['q']))
                ->orWhereHas('user', fn ($u) => $u->where('email', 'like', Page::like((string) $f['q']))->orWhere('name', 'like', Page::like((string) $f['q'])))))
            ->latest('id');
    }

    /** @return array<string, mixed> */
    private static function row(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'actor' => $log->user !== null ? ['name' => $log->user->name, 'email' => $log->user->email] : null,
            'subjectType' => $log->subject_type !== null ? class_basename($log->subject_type) : null,
            'subjectId' => $log->subject_id,
            'ip' => $log->ip,
            'createdAt' => $log->created_at->toIso8601String(),
        ];
    }

    /** Cells starting with = + - @ are prefixed so spreadsheets don't run them as formulas. */
    private static function safeCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
