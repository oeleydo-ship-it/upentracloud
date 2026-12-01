<?php

declare(strict_types=1);

namespace App\Http\Controllers\Monitoring;

use App\Domains\Applications\Models\Application;
use App\Domains\Monitoring\Logs\LogFilters;
use App\Domains\Monitoring\Logs\LogReader;
use App\Domains\Monitoring\Logs\LogTarget;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Scheduling\Services\ProcessInspector;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Central log viewer: any log of the team's servers, apps and workers, read live. */
class LogsController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Server::class);

        $servers = Server::query()->orderBy('name')->get();
        $serverUlids = $servers->pluck('ulid', 'id');

        return Inertia::render('logs/index', [
            'servers' => $servers->map(fn (Server $s) => [
                'ulid' => $s->ulid, 'name' => $s->name, 'ready' => $s->status === ServerStatus::Ready,
            ])->values()->all(),
            'apps' => Application::query()->orderBy('name')->get()->map(fn (Application $a) => [
                'ulid' => $a->ulid, 'name' => $a->name, 'serverUlid' => $serverUlids[$a->server_id] ?? null,
                'docker' => LogReader::usesDocker($a),
            ])->values()->all(),
            'workers' => Worker::query()->with('application')->orderBy('id')->get()->map(fn (Worker $w) => [
                'ulid' => $w->ulid,
                'serverUlid' => $serverUlids[$w->server_id] ?? null,
                'kind' => ProcessInspector::kind($w),
                'label' => ($w->application !== null ? $w->application->name.' · ' : '').ProcessInspector::kind($w).' #'.$w->id,
            ])->values()->all(),
            'serverSources' => collect(LogReader::SERVER_SOURCES)->map(fn (array $spec, string $key) => [
                'key' => $key,
                'label' => $spec['label'],
                'since' => array_key_exists('unit', $spec) || ($spec['dated'] ?? false),
            ])->values()->all(),
            'appSources' => collect(LogReader::APP_SOURCES)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'initial' => $request->only(['server', 'app', 'worker', 'source']),
        ]);
    }

    public function read(Request $request, LogReader $logs): JsonResponse
    {
        $data = $request->validate([
            'server' => ['required', 'string', 'max:26'],
            'source' => ['required', 'string', 'max:40'],
            'app' => ['nullable', 'string', 'max:26'],
            'worker' => ['nullable', 'string', 'max:26'],
            'lines' => ['nullable', 'integer', 'min:50', 'max:1000'],
            'level' => ['nullable', Rule::in(LogReader::LEVELS)],
            'q' => ['nullable', 'string', 'max:200'],
            'since' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);

        // Team scope: another team's server, app or worker is simply not found.
        $server = Server::query()->where('ulid', $data['server'])->firstOrFail();
        Gate::authorize('view', $server);

        $target = match (true) {
            ($data['worker'] ?? null) !== null => LogTarget::worker(
                Worker::query()->where('ulid', $data['worker'])->where('server_id', $server->id)->firstOrFail(),
            ),
            ($data['app'] ?? null) !== null => LogTarget::app(
                Application::query()->where('ulid', $data['app'])->where('server_id', $server->id)->firstOrFail(),
                in_array($data['source'], array_keys(LogReader::APP_SOURCES), true) ? $data['source'] : abort(422, 'Unknown app log.'),
            ),
            default => LogTarget::server(array_key_exists($data['source'], LogReader::SERVER_SOURCES) ? $data['source'] : abort(422, 'Unknown server log.')),
        };

        if ($server->status !== ServerStatus::Ready) {
            return response()->json(['error' => "{$server->name} is not ready, so its logs can't be read."], 422);
        }

        $filters = new LogFilters(
            lines: (int) ($data['lines'] ?? 200),
            level: $data['level'] ?? 'all',
            search: trim((string) ($data['q'] ?? '')),
            since: isset($data['since']) ? Date::createFromFormat('Y-m-d\TH:i', $data['since']) : null,
        );

        try {
            $result = $logs->read($server, $target, $filters);
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([...$result, 'readAt' => Date::now()->toIso8601String()]);
    }
}
