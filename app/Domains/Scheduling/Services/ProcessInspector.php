<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Services;

use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Support\Collection;

/**
 * Read-only views of what runs on a server: each worker's processes from
 * `supervisorctl status` (state, pid, uptime) and the busiest processes from `ps`.
 */
final class ProcessInspector
{
    public const TOP = 20;

    public function __construct(private readonly SshService $ssh) {}

    /**
     * @return array<string, array{state: string, processes: list<array{name: string, state: string, pid: int|null, uptime: string|null, detail: string|null}>}>
     *
     * @throws SshException
     */
    public function workers(Server $server): array
    {
        $workers = Worker::withoutTeamScope()->where('server_id', $server->id)->orderBy('id')->get();
        if ($workers->isEmpty()) {
            return [];
        }

        $output = $this->ssh->execute($server, 'supervisorctl status || true', timeout: 20)->output;

        return self::parseWorkers($output, $workers);
    }

    /**
     * @param  Collection<int, Worker>  $workers
     * @return array<string, array{state: string, processes: list<array{name: string, state: string, pid: int|null, uptime: string|null, detail: string|null}>}>
     */
    public static function parseWorkers(string $output, Collection $workers): array
    {
        $byWorker = [];
        // upentra-worker-12:upentra-worker-12_00   RUNNING   pid 4242, uptime 1:02:03
        preg_match_all('/^upentra-worker-(\d+):(\S+)\s+([A-Z]+)\s*(.*)$/m', $output, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $id, $name, $state, $rest]) {
            $rest = trim($rest);
            $pid = preg_match('/pid (\d+)/', $rest, $p) === 1 ? (int) $p[1] : null;
            $uptime = preg_match('/uptime (.+)$/', $rest, $u) === 1 ? trim($u[1]) : null;

            $byWorker[(int) $id][] = [
                'name' => $name,
                'state' => strtolower($state),
                'pid' => $pid,
                'uptime' => $uptime,
                'detail' => $pid === null && $rest !== '' ? mb_substr($rest, 0, 200) : null,
            ];
        }

        $summary = WorkerStatus::parse($output, $workers);

        return $workers->mapWithKeys(fn (Worker $w) => [$w->ulid => [
            'state' => $summary[$w->ulid] ?? 'unknown',
            'processes' => $byWorker[$w->id] ?? [],
        ]])->all();
    }

    /**
     * @return list<array{pid: int, user: string, cpu: float, memory: float, elapsedSeconds: int, command: string}>
     *
     * @throws SshException
     */
    public function top(Server $server): array
    {
        $output = $this->ssh->execute($server, 'ps -eo pid=,user=,pcpu=,pmem=,etimes=,args= --sort=-pcpu | head -n '.(self::TOP + 1), timeout: 20)->output;

        return self::parseTop($output);
    }

    /** @return list<array{pid: int, user: string, cpu: float, memory: float, elapsedSeconds: int, command: string}> */
    public static function parseTop(string $output): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            if (preg_match('/^\s*(\d+)\s+(\S+)\s+([\d.]+)\s+([\d.]+)\s+(\d+)\s+(.*)$/', $line, $m) !== 1) {
                continue;
            }
            if (str_starts_with(trim($m[6]), 'ps -eo pid=')) {
                continue; // the ps that produced this list
            }
            $rows[] = [
                'pid' => (int) $m[1],
                'user' => $m[2],
                'cpu' => (float) $m[3],
                'memory' => (float) $m[4],
                'elapsedSeconds' => (int) $m[5],
                'command' => mb_substr(trim($m[6]), 0, 300),
            ];
        }

        return array_slice($rows, 0, self::TOP);
    }

    /** queue | horizon | reverb | scheduler | custom, from the command. */
    public static function kind(Worker $worker): string
    {
        return match (true) {
            str_contains($worker->command, 'artisan horizon') => 'horizon',
            str_contains($worker->command, 'artisan reverb:start') => 'reverb',
            str_contains($worker->command, 'artisan queue:work'), str_contains($worker->command, 'artisan queue:listen') => 'queue',
            str_contains($worker->command, 'artisan schedule:work') => 'scheduler',
            default => 'custom',
        };
    }
}
