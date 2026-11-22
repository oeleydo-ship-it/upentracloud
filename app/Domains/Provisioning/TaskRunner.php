<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;

/**
 * Runs a script on a server as a recorded ServerTask, streaming its output live
 * (see TaskOutputStream) and recording the outcome.
 */
final class TaskRunner
{
    public const MAX_OUTPUT_BYTES = TaskOutputStream::MAX_OUTPUT_BYTES;

    public function __construct(private readonly SshService $ssh) {}

    /**
     * @throws SshException when the server can't be reached (the task is marked failed first)
     */
    public function run(Server $server, string $name, string $script, ?User $by = null, int $timeout = 1800): ServerTask
    {
        $task = ServerTask::query()->create([
            'server_id' => $server->id,
            'user_id' => $by?->id,
            'name' => $name,
            'status' => ServerTaskStatus::Running,
            'started_at' => now(),
        ]);

        $stream = new TaskOutputStream($server, $task);

        try {
            $result = $this->ssh->runScript($server, $script, $stream->write(...), $timeout);
        } catch (SshException $e) {
            $stream->write("\n".$e->getMessage()."\n");
            $stream->flush();
            $task->forceFill(['status' => ServerTaskStatus::Failed, 'finished_at' => now()])->save();

            throw $e;
        }

        $stream->flush();

        $task->forceFill([
            'status' => match (true) {
                $result->timedOut => ServerTaskStatus::TimedOut,
                $result->exitCode === 0 => ServerTaskStatus::Finished,
                default => ServerTaskStatus::Failed,
            },
            'exit_code' => $result->timedOut ? null : $result->exitCode,
            'finished_at' => now(),
        ])->save();

        return $task;
    }
}
