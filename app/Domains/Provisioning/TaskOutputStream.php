<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Events\ServerTaskOutput;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;

/**
 * Buffers live task output and flushes it (persist + broadcast) when the buffer
 * reaches 4 KB or a second has passed. Persisted output keeps the last 1 MB.
 */
final class TaskOutputStream
{
    public const MAX_OUTPUT_BYTES = 1_048_576;

    private const CHUNK_BYTES = 4096;

    private string $buffer = '';

    private float $lastFlush;

    public function __construct(
        private readonly Server $server,
        private readonly ServerTask $task,
    ) {
        $this->lastFlush = microtime(true);
    }

    public function write(string $chunk): void
    {
        $this->buffer .= $chunk;

        if (strlen($this->buffer) >= self::CHUNK_BYTES || microtime(true) - $this->lastFlush >= 1.0) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }

        $output = $this->task->output.$this->buffer;

        if (strlen($output) > self::MAX_OUTPUT_BYTES) {
            $output = substr($output, -self::MAX_OUTPUT_BYTES);
        }

        $this->task->forceFill(['output' => $output])->save();
        LiveUpdate::send(new ServerTaskOutput($this->server->ulid, $this->task->ulid, $this->buffer));

        $this->buffer = '';
        $this->lastFlush = microtime(true);
    }
}
