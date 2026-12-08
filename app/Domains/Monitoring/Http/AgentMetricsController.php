<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Http;

use App\Domains\Monitoring\Buffers\MetricsBuffer;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
            // Optional since agent v2; older agents keep working without them.
            'load5' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'load15' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'swap_used_mb' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:16777216'],
            'swap_total_mb' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:16777216'],
            'disk_read_bytes' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'disk_write_bytes' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'processes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:4194304'],
            'uptime_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3153600000'],
            'cpu_cores' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:4096'],
            'os_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'kernel' => ['sometimes', 'nullable', 'string', 'max:120'],
            'partitions' => ['sometimes', 'array', 'max:20'],
            'partitions.*.mount' => ['required', 'string', 'max:255'],
            'partitions.*.total_gb' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'partitions.*.used_gb' => ['required', 'numeric', 'min:0', 'max:99999999'],
            // Since agent v3: the ports sshd listens on (sshd -T).
            'ssh_ports' => ['sometimes', 'array', 'max:8'],
            'ssh_ports.*' => ['required', 'integer', 'between:1,65535'],
        ]);

        $optionalInt = fn (string $key): ?int => isset($data[$key]) ? (int) $data[$key] : null;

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
            // Every row carries every key so the bulk insert in FlushMetrics stays uniform.
            'load5' => isset($data['load5']) ? (float) $data['load5'] : null,
            'load15' => isset($data['load15']) ? (float) $data['load15'] : null,
            'swap_used_mb' => $optionalInt('swap_used_mb'),
            'swap_total_mb' => $optionalInt('swap_total_mb'),
            'disk_read_bytes' => $optionalInt('disk_read_bytes'),
            'disk_write_bytes' => $optionalInt('disk_write_bytes'),
            'processes' => $optionalInt('processes'),
            'uptime_seconds' => $optionalInt('uptime_seconds'),
        ]);

        self::systemInfo($server, $data);

        if (isset($data['ssh_ports']) && is_array($data['ssh_ports'])) {
            self::sshPorts($server, array_values(array_unique(array_map('intval', $data['ssh_ports']))));
        }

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

    /**
     * OS, kernel, cores and partitions change rarely, so they are written only when they differ.
     *
     * @param  array<string, mixed>  $data
     */
    private static function systemInfo(Server $server, array $data): void
    {
        $info = [];

        foreach (['os_name', 'kernel'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $info[$key] = trim($data[$key]);
            }
        }

        if (isset($data['cpu_cores'])) {
            $info['cpu_cores'] = (int) $data['cpu_cores'];
        }

        if (isset($data['partitions']) && is_array($data['partitions'])) {
            $info['disk_partitions'] = array_values(array_map(fn (array $p) => [
                'mount' => (string) $p['mount'],
                'totalGb' => round((float) $p['total_gb'], 2),
                'usedGb' => round((float) $p['used_gb'], 2),
            ], $data['partitions']));
        }

        $changed = array_filter($info, fn ($value, string $key) => $server->getAttribute($key) != $value, ARRAY_FILTER_USE_BOTH);

        if ($changed !== []) {
            $server->forceFill($changed)->saveQuietly();
        }
    }

    /**
     * Keeps the port Upentra connects on in step with sshd: when SSH moved to another port
     * (by hand or by a hardening script), Upentra follows it to the first port sshd reports.
     * The host key is still pinned, so this can only ever lead back to the same machine.
     *
     * @param  list<int>  $ports
     */
    private static function sshPorts(Server $server, array $ports): void
    {
        if ($ports === []) {
            return;
        }

        if ($server->sshd_ports !== $ports) {
            $server->forceFill(['sshd_ports' => $ports])->saveQuietly();
        }

        // Several ports and none of them ours: leave the choice to the team (the deploy error names them).
        if (in_array($server->ssh_port, $ports, true) || count($ports) > 1) {
            return;
        }

        $old = $server->ssh_port;
        $server->forceFill(['ssh_port' => $ports[0]])->saveQuietly();
        Cache::forget(ProbeServer::failuresKey($server->id));
        Cache::forget(ProbeServer::nextAttemptKey($server->id));
        $server->events()->create([
            'from_status' => $server->status->value,
            'to_status' => $server->status->value,
            'message' => "SSH port changed from {$old} to {$ports[0]}: the server reports sshd listening there",
        ]);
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
        Cache::forget(ProbeServer::failuresKey($server->id));
        Cache::forget(ProbeServer::nextAttemptKey($server->id));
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
