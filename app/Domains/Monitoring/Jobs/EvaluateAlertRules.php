<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Jobs;

use App\Domains\Monitoring\Models\AlertRule;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\ServerMetric;
use Illuminate\Support\Facades\Date;

/**
 * Runs every minute. For each enabled rule on a ready server, averages the metric over the
 * rule's window of raw agent samples. At least MIN_SAMPLES values are needed; with fewer,
 * nothing changes (missing data is not the same as healthy). Offline servers are covered by
 * the offline alert instead.
 */
final class EvaluateAlertRules
{
    public const MIN_SAMPLES = 2;

    public function handle(AlertManager $alerts): void
    {
        AlertRule::withoutTeamScope()->where('enabled', true)->with('server')->lazyById()
            ->each(function (AlertRule $rule) use ($alerts): void {
                $server = $rule->server;
                if ($server->status !== ServerStatus::Ready) {
                    return;
                }

                $expression = $rule->metric->sampleExpression();
                $row = ServerMetric::query()
                    ->where('server_id', $rule->server_id)
                    ->where('recorded_at', '>=', Date::now()->subMinutes($rule->duration_minutes))
                    ->selectRaw("COUNT({$expression}) as samples, AVG({$expression}) as value")
                    ->toBase()
                    ->first();

                if ($row === null || (int) $row->samples < self::MIN_SAMPLES || $row->value === null) {
                    return;
                }

                $value = (float) $row->value;
                $threshold = (float) $rule->threshold;

                if ($value < $threshold) {
                    $alerts->resolve($rule->fingerprint());

                    return;
                }

                $alerts->trigger($server, $rule->fingerprint(), [
                    'type' => 'metric',
                    'alert_rule_id' => $rule->id,
                    'metric' => $rule->metric,
                    'severity' => $rule->severity,
                    'title' => "{$server->name}: {$rule->metric->label()} at {$rule->metric->format($value)}",
                    'message' => sprintf(
                        'Average over the last %d min is %s (threshold %s).',
                        $rule->duration_minutes,
                        $rule->metric->format($value),
                        $rule->metric->format($threshold),
                    ),
                    'value' => round($value, 2),
                ]);
            });
    }
}
