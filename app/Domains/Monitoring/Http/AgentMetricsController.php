<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Http;

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /api/agent/metrics, called every 30 s by the agent on each server.
 * Authenticated by "Bearer {server ulid}.{secret}"; only the secret's hash is stored.
 */
final class AgentMetricsController
{
    private const CLOCK_SKEW_MINUTES = 5;

    public const SERVICES = ['nginx', 'php8.4-fpm', 'mysql', 'redis-server', 'supervisor', 'postgresql'];

    public function __invoke(Request $request, MetricsBuffer $buffer): JsonResponse
    {
        $server = self::authenticate($request) ?? abort(401, 'Unknown agent token.');

        $data = $request->validate([
            'recorded_at' => ['nullable', 'string', 'max:40'],
            'cpu_percent' => ['required', 'numeric', 'between:0,100'],
            'load1' => ['required', 'numeric', 'min:0', 'max:100000'],
            // Upper bounds match the server_metrics columns (unsigned int, decimal(10,2)) so one
            // bad sample can never make a bulk insert fail for every other server.
            'memory_used_mb' => ['required', 'integer', 'min:0', 'max:16777216'],
            'memory_total_mb' => ['required', 'integer', 'min:1', 'max:16777216'],
            'disk_used_gb' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'disk_total_gb' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'net_rx_bytes' => ['required', 'integer', 'min:0'],
            'net_tx_bytes' => ['required', 'integer', 'min:0'],
            'services' => ['sometimes', 'array', 'max:20'],
        ]);

        $buffer->push([
            'server_id' => $server->id,
            'recorded_at' => self::recordedAt($data['recorded_at'] ?? null)->toDateTimeString(),
            'cpu_percent' => (float) $data['cpu_percent'],
            'load1' => (float) $data['load1'],
            'memory_used_mb' => (int) $data['memory_used_mb'],
            'memory_total_mb' => (int) $data['memory_total_mb'],
            'disk_used_gb' => (float) $data['disk_used_gb'],
            'disk_total_gb' => (float) $data['disk_total_gb'],
            'net_rx_bytes' => (int) $data['net_rx_bytes'],
            'net_tx_bytes' => (int) $data['net_tx_bytes'],
        ]);

        CheckHeartbeats::recordIngest();

        if ($server->last_seen_at === null || $server->last_seen_at->lt(now()->subSeconds(30))) {
            $server->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        if (isset($data['services']) && is_array($data['services'])) {
            $services = self::services($data['services']);
            $stored = $server->service_status ?? [];
            ksort($stored); // MySQL reorders JSON keys, so compare sorted

            if ($services !== $stored) {
                $server->forceFill(['service_status' => $services])->saveQuietly();
            }
        }

        self::backOnline($server);

        return response()->json(['ok' => true], 202);
    }

    /** The server owning this bearer token, or null. Team scope is bypassed: agents have no user. */
    public static function authenticate(Request $request): ?Server
    {
        $token = (string) $request->bearerToken();

        if (preg_match('/^([0-9A-Za-z]{26})\.([A-Za-z0-9]{40})$/', $token, $parts) !== 1) {
            return null;
        }

        $server = Server::withoutTeamScope()->where('ulid', $parts[1])->first();

        if ($server === null || $server->agent_token_hash === null || $server->status === ServerStatus::Deleted) {
            return null;
        }

        return hash_equals($server->agent_token_hash, hash('sha256', $parts[2])) ? $server : null;
    }

    /**
     * Only a server marked offline for missing heartbeats comes back: one powered off
     * in the panel has no unreachable_since and stays offline.
     */
    private static function backOnline(Server $server): void
    {
        if ($server->status !== ServerStatus::Offline || $server->unreachable_since === null) {
            return;
        }

        try {
            $server->transitionTo(ServerStatus::Ready, 'Heartbeat received');
        } catch (StaleServerState) {
            return;
        }

        $server->forceFill(['unreachable_since' => null])->saveQuietly();
        ServerCameOnline::dispatch($server->id);
    }

    /**
     * Known services only, with states limited to what the agent reports.
     *
     * @param  array<mixed>  $reported
     * @return array<string, string>
     */
    private static function services(array $reported): array
    {
        $services = [];

        foreach (self::SERVICES as $name) {
            if (array_key_exists($name, $reported)) {
                $state = $reported[$name];
                $services[$name] = is_string($state) && in_array($state, ['active', 'inactive', 'failed'], true) ? $state : 'unknown';
            }
        }

        ksort($services);

        return $services;
    }

    private static function recordedAt(?string $value): CarbonImmutable
    {
        try {
            $at = $value !== null ? CarbonImmutable::parse($value)->utc() : null;
        } catch (Throwable) {
            $at = null;
        }

        $now = CarbonImmutable::now();

        return $at !== null && abs($at->diffInMinutes($now)) <= self::CLOCK_SKEW_MINUTES ? $at : $now;
    }
}
