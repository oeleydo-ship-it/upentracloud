<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Events\ServerTaskOutput;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Shared\Support\LiveOutputBuffer;

/** Live output of a server task: persisted on the task row, broadcast on `servers.{ulid}`. */
final class TaskOutputStream
{
    public const MAX_OUTPUT_BYTES = LiveOutputBuffer::MAX_OUTPUT_BYTES;

    public const BROADCAST_BYTES = LiveOutputBuffer::BROADCAST_BYTES;

    private readonly LiveOutputBuffer $buffer;

    public function __construct(Server $server, ServerTask $task)
    {
        $this->buffer = new LiveOutputBuffer(
            stored: fn (): string => $task->output,
            persist: fn (string $output) => $task->forceFill(['output' => $output])->save(),
            broadcast: fn (string $piece) => LiveUpdate::send(new ServerTaskOutput($server->ulid, $task->ulid, $piece)),
        );
    }

    public function write(string $chunk): void
    {
        $this->buffer->write($chunk);
    }

    public function flush(): void
    {
        $this->buffer->flush();
    }

    public function close(): void
    {
        $this->buffer->close();
    }
}
