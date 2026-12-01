<?php

declare(strict_types=1);

namespace App\Domains\Servers\Jobs;

use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Servers\Terminal\TerminalRelay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Holds one interactive terminal for its whole life (up to 2 hours), on the `terminals`
 * queue so it never blocks deploys. One worker process per open terminal.
 */
final class RunTerminalSession implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'terminals';

    public int $tries = 1;

    public int $timeout = 7500;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $sessionId)
    {
        $this->onConnection((string) config('queue.terminal_connection'));
        $this->onQueue(self::QUEUE);
    }

    public function handle(TerminalRelay $relay): void
    {
        $session = TerminalSession::withoutTeamScope()->find($this->sessionId);

        if ($session !== null && $session->status === 'starting') {
            $relay->run($session);
        }
    }

    public function failed(?Throwable $e): void
    {
        $session = TerminalSession::withoutTeamScope()->find($this->sessionId);

        if ($session !== null && $session->isActive()) {
            app(TerminalRelay::class)->end($session, 'The terminal stopped unexpectedly.', failed: true);
        }
    }
}
