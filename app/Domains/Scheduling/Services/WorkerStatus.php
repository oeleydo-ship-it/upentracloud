<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Services;

use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Support\Collection;

/** Live worker state from `supervisorctl status`. Read-only, so it isn't logged as a task. */
final class WorkerStatus
{
    public function __construct(private readonly SshService $ssh) {}

    /** @return array<string, string> worker ulid => running|stopped|starting|fatal|unknown */
    public function for(Server $server): array
    {
        $workers = Worker::withoutTeamScope()->where('server_id', $server->id)->orderBy('id')->get();

        if ($workers->isEmpty()) {
            return [];
        }

        try {
            // supervisorctl exits non-zero whenever a program isn't running; the output is what matters.
            $output = $this->ssh->execute($server, 'supervisorctl status || true', timeout: 20)->output;
        } catch (SshException) {
            $output = '';
        }

        return self::parse($output, $workers);
    }

    /**
     * @param  Collection<int, Worker>  $workers
     * @return array<string, string>
     */
    public static function parse(string $output, Collection $workers): array
    {
        $states = [];
        preg_match_all('/^upentra-worker-(\d+):\S+\s+([A-Z]+)/m', $output, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $id, $state]) {
            $states[(int) $id][] = $state;
        }

        return $workers->mapWithKeys(fn (Worker $worker) => [$worker->ulid => self::summarise($states[$worker->id] ?? [])])->all();
    }

    /** @param  list<string>  $states */
    private static function summarise(array $states): string
    {
        return match (true) {
            $states === [] => 'unknown',
            in_array('FATAL', $states, true) => 'fatal',
            array_intersect($states, ['STARTING', 'BACKOFF']) !== [] => 'starting',
            array_diff($states, ['RUNNING']) === [] => 'running',
            array_diff($states, ['STOPPED', 'STOPPING', 'EXITED']) === [] => 'stopped',
            default => 'unknown',
        };
    }
}
