<?php

declare(strict_types=1);

namespace App\Domains\Billing\Jobs;

use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Models\Server;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

/**
 * Daily: each server's network traffic for a day (in + out bytes), from the 5-minute
 * rollups' rates × 300 s. Tracked for usage reporting only, not billed (spec §9.1).
 */
final class RecordBandwidth
{
    public function handle(?CarbonInterface $day = null): void
    {
        $start = Date::parse(($day ?? Date::now()->subDay())->format('Y-m-d'));
        $end = $start->copy()->addDay();

        $totals = ServerMetricRollup::query()
            ->where('resolution', ServerMetricRollup::FIVE_MINUTES)
            ->where('bucket_at', '>=', $start)->where('bucket_at', '<', $end)
            ->groupBy('server_id')
            ->selectRaw('server_id, sum((net_rx_bps + net_tx_bps) * 300) as bytes')
            ->pluck('bytes', 'server_id');

        foreach ($totals as $serverId => $bytes) {
            $teamId = Server::withoutTeamScope()->withTrashed()->whereKey($serverId)->value('team_id');

            if ($teamId === null) {
                continue;
            }

            UsageRecord::withoutTeamScope()->upsert([[
                'ulid' => (string) str()->ulid(),
                'team_id' => $teamId,
                'server_id' => $serverId,
                'kind' => UsageRecord::BANDWIDTH,
                'period' => $start->format('Y-m'),
                'hour_at' => $start,
                'quantity' => (int) $bytes,
                'amount' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['server_id', 'kind', 'hour_at'], ['quantity', 'updated_at']);
        }
    }
}
