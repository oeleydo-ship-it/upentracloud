<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Monitoring\Enums\AlertMetric;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\AlertRule;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerMetric;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Monitoring\AlertController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The server's health panel: system facts from the agent's latest samples, its alerts and
 * its alert rules. Everything shown comes from stored agent data; missing values stay null.
 */
class ServerHealthController extends Controller
{
    public function show(Server $server): JsonResponse
    {
        Gate::authorize('view', $server);

        $samples = ServerMetric::query()->where('server_id', $server->id)->orderByDesc('recorded_at')->limit(2)->get();
        $latest = $samples->first();
        $previous = $samples->get(1);

        $rate = function (string $column) use ($latest, $previous): ?int {
            if ($latest === null || $previous === null || $latest->{$column} === null || $previous->{$column} === null) {
                return null;
            }
            $seconds = $latest->recorded_at->getTimestamp() - $previous->recorded_at->getTimestamp();

            return $seconds > 0 ? (int) round(max(0, $latest->{$column} - $previous->{$column}) / $seconds) : null;
        };

        return response()->json([
            'system' => [
                'os' => $server->os_name,
                'kernel' => $server->kernel,
                'cpuCores' => $server->cpu_cores,
                'partitions' => $server->disk_partitions ?? [],
            ],
            'latest' => $latest === null ? null : [
                'recordedAt' => $latest->recorded_at->toIso8601String(),
                'uptimeSeconds' => $latest->uptime_seconds,
                'load1' => (float) $latest->load1,
                'load5' => $latest->load5 !== null ? (float) $latest->load5 : null,
                'load15' => $latest->load15 !== null ? (float) $latest->load15 : null,
                'processes' => $latest->processes,
                'swapUsedMb' => $latest->swap_used_mb,
                'swapTotalMb' => $latest->swap_total_mb,
                'diskReadBps' => $rate('disk_read_bytes'),
                'diskWriteBps' => $rate('disk_write_bytes'),
            ],
            'rules' => AlertRule::query()->where('server_id', $server->id)->orderBy('id')->get()->map(fn (AlertRule $r) => [
                'ulid' => $r->ulid,
                'metric' => $r->metric->value,
                'metricLabel' => $r->metric->label(),
                'isPercent' => $r->metric->isPercent(),
                'threshold' => (float) $r->threshold,
                'durationMinutes' => $r->duration_minutes,
                'severity' => $r->severity->value,
                'enabled' => $r->enabled,
            ])->values()->all(),
            'alerts' => Alert::query()->with(['server', 'acknowledgedBy'])->where('server_id', $server->id)
                ->whereIn('status', AlertStatus::unresolved())->latest('id')->get()
                ->map(fn (Alert $a) => AlertController::present($a))->values()->all(),
            'metrics' => array_map(fn (AlertMetric $m) => ['value' => $m->value, 'label' => $m->label(), 'isPercent' => $m->isPercent()], AlertMetric::cases()),
            'canManage' => Gate::allows('manage', $server),
        ]);
    }

    public function storeRule(Request $request, Server $server): RedirectResponse
    {
        Gate::authorize('manage', $server);

        AlertRule::query()->create([...$this->validated($request), 'team_id' => $server->team_id, 'server_id' => $server->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Alert rule added.']);

        return back();
    }

    public function updateRule(Request $request, Server $server, AlertRule $rule, AlertManager $alerts): RedirectResponse
    {
        Gate::authorize('manage', $server);
        abort_unless($rule->server_id === $server->id, 404);

        $rule->update($this->validated($request));
        if (! $rule->enabled) {
            $alerts->resolve($rule->fingerprint(), $request->user());
        }

        return back();
    }

    public function destroyRule(Request $request, Server $server, AlertRule $rule, AlertManager $alerts): RedirectResponse
    {
        Gate::authorize('manage', $server);
        abort_unless($rule->server_id === $server->id, 404);

        $alerts->resolve($rule->fingerprint(), $request->user());
        $rule->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Alert rule removed.']);

        return back();
    }

    /** @return array{metric: string, threshold: float, duration_minutes: int, severity: string, enabled: bool} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'metric' => ['required', Rule::enum(AlertMetric::class)],
            'threshold' => ['required', 'numeric', 'min:0'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'severity' => ['required', Rule::enum(AlertSeverity::class)],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $metric = AlertMetric::from($data['metric']);
        if ((float) $data['threshold'] > $metric->maxThreshold()) {
            throw ValidationException::withMessages([
                'threshold' => "The threshold can be at most {$metric->maxThreshold()}.",
            ]);
        }

        return [
            'metric' => $metric->value,
            'threshold' => (float) $data['threshold'],
            'duration_minutes' => (int) $data['duration_minutes'],
            'severity' => $data['severity'],
            'enabled' => (bool) ($data['enabled'] ?? true),
        ];
    }
}
