<?php

declare(strict_types=1);

namespace App\Domains\Servers\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Terminal traffic for the one user who owns the session (private-terminal.{ulid}).
 * kind: output (base64 data) | ready | ended | error.
 */
final class TerminalOutput implements ShouldBroadcastNow
{
    public function __construct(
        public readonly string $session,
        public readonly int $seq,
        public readonly string $kind,
        public readonly string $data = '',
        public readonly ?string $message = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("terminal.{$this->session}");
    }

    public function broadcastAs(): string
    {
        return 'terminal.output';
    }

    /** @return array{seq: int, kind: string, data: string, message: string|null} */
    public function broadcastWith(): array
    {
        return ['seq' => $this->seq, 'kind' => $this->kind, 'data' => $this->data, 'message' => $this->message];
    }
}
