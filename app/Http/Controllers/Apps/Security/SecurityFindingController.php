<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps\Security;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\WordPressSecurity\Actions\QueuePluginAction;
use App\Domains\WordPressSecurity\Actions\StartScan;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Presenters\SecurityPresenter;
use App\Domains\WordPressSecurity\Services\SecurityAlerts;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Vulnerability findings and what can be done about them. */
class SecurityFindingController extends Controller
{
    public function __construct(
        private readonly SecurityPresenter $presenter,
        private readonly SecurityAlerts $alerts,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        SecurityController::wordpressOnly($app);

        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(FindingStatus::class)],
            'severity' => ['nullable', Rule::enum(Severity::class)],
        ]);

        $findings = WpSecurityFinding::query()->with('vulnerability')->where('application_id', $app->id)
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['severity'] ?? null, fn ($q, $severity) => $q->where('severity', $severity))
            ->latest('last_seen_at')->limit(500)->get()
            ->sortBy([
                fn (WpSecurityFinding $a, WpSecurityFinding $b) => ($a->status === FindingStatus::Open ? 0 : 1) <=> ($b->status === FindingStatus::Open ? 0 : 1),
                fn (WpSecurityFinding $a, WpSecurityFinding $b) => $b->severity->rank() <=> $a->severity->rank(),
            ])->values();

        return response()->json([
            'data' => $findings->map(fn (WpSecurityFinding $f) => $this->presenter->finding($f))->all(),
            'attribution' => SecurityPresenter::ATTRIBUTION,
        ]);
    }

    public function ignore(Request $request, Application $app, string $finding): JsonResponse
    {
        Gate::authorize('update', $app);
        SecurityController::wordpressOnly($app);

        $reason = trim((string) $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']])['reason']);
        $record = $this->find($app, $finding);
        if ($record->status === FindingStatus::Resolved) {
            return response()->json(['error' => 'This vulnerability is already resolved.'], 422);
        }

        /** @var User $user */
        $user = $request->user();
        $record->forceFill(['status' => FindingStatus::Ignored, 'ignore_reason' => $reason, 'ignored_by' => $user->id, 'ignored_at' => Date::now()])->save();

        return $this->changed($app, $record, $user, 'finding_ignore', 'wordpress.finding_ignored', ['reason' => $reason]);
    }

    public function unignore(Request $request, Application $app, string $finding): JsonResponse
    {
        Gate::authorize('update', $app);
        SecurityController::wordpressOnly($app);

        $record = $this->find($app, $finding);
        if ($record->status === FindingStatus::Ignored) {
            $record->forceFill(['status' => FindingStatus::Open, 'ignore_reason' => null, 'ignored_by' => null, 'ignored_at' => null])->save();
        }

        /** @var User $user */
        $user = $request->user();

        return $this->changed($app, $record, $user, 'finding_unignore', 'wordpress.finding_unignored');
    }

    /** "Mark resolved" re-checks the site; the finding resolves only if the scan no longer finds it. */
    public function verify(Request $request, Application $app, string $finding, StartScan $start): JsonResponse
    {
        Gate::authorize('update', $app);
        SecurityController::wordpressOnly($app);
        $this->find($app, $finding);

        /** @var User $user */
        $user = $request->user();

        return response()->json(['scan' => $this->presenter->scan($start->handle($app, $user, 'verify'))], 201);
    }

    public function update(Request $request, Application $app, string $finding, QueuePluginAction $queue): JsonResponse
    {
        Gate::authorize('update', $app);
        SecurityController::wordpressOnly($app);

        $record = $this->find($app, $finding);
        if ($record->component_type === 'core') {
            return response()->json(['error' => "Update WordPress core from the app's Updates panel."], 422);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var 'plugin'|'theme' $type */
        $type = $record->component_type;

        return response()->json(['action' => $this->presenter->action($queue->update($app, $user, $type, $record->component_slug))], 201);
    }

    private function find(Application $app, string $ulid): WpSecurityFinding
    {
        return WpSecurityFinding::query()->with('vulnerability')->where('application_id', $app->id)->where('ulid', $ulid)->firstOrFail();
    }

    /** @param  array<string, mixed>  $details */
    private function changed(Application $app, WpSecurityFinding $finding, User $user, string $kind, string $audit, array $details = []): JsonResponse
    {
        WpSecurityAction::query()->create([
            'team_id' => $app->team_id,
            'application_id' => $app->id,
            'user_id' => $user->id,
            'kind' => $kind,
            'target' => $finding->component_slug,
            'status' => ActionStatus::Succeeded,
            'message' => mb_substr(($finding->vulnerability->title ?? $finding->vulnerability_uuid).(isset($details['reason']) ? " — {$details['reason']}" : ''), 0, 500),
            'finished_at' => Date::now(),
        ]);
        $this->audit->record($audit, $app, ['finding' => $finding->ulid, 'advisory' => $finding->vulnerability_uuid, ...$details]);
        $this->alerts->sync($app);

        return response()->json(['finding' => $this->presenter->finding($finding->fresh(['vulnerability']) ?? $finding)]);
    }
}
