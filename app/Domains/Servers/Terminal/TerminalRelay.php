<?php

declare(strict_types=1);

namespace App\Domains\Servers\Terminal;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Events\TerminalOutput;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Ssh\Contracts\InteractiveShell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\Date;

/**
 * Holds one PTY open and moves bytes: browser messages (mailbox) → shell, shell output →
 * Reverb (private-terminal.{ulid}). Runs inside a queue worker; see RunTerminalSession.
 */
final class TerminalRelay
{
    public const ATTACH_WAIT_SECONDS = 20;

    public const HEARTBEAT_TIMEOUT_SECONDS = 90;

    public const IDLE_INPUT_SECONDS = 1800;

    public const MAX_SECONDS = 7200;

    public const READ_TIMEOUT = 0.05;

    /** Raw bytes per broadcast (base64 makes it ~11 KB, under Reverb's message limit). */
    public const CHUNK = 8192;

    private int $seq = 0;

    private ?InteractiveShell $shell = null;

    public function __construct(
        private readonly SshService $ssh,
        private readonly TerminalMailbox $mailbox,
        private readonly AuditLogger $audit,
    ) {}

    /** $maxLoops bounds the loop in tests; null runs until the session ends. */
    public function run(TerminalSession $session, ?int $maxLoops = null): void
    {
        $session->loadMissing('server');
        $loops = 0;

        // 1. Wait for the browser to subscribe and say "attach", so no output is lost.
        // Keystrokes that arrive before the shell is open are kept and replayed once it is.
        $deadline = Date::now()->addSeconds(self::ATTACH_WAIT_SECONDS);
        $attached = false;
        $pending = [];
        while (! $attached) {
            foreach ($this->mailbox->drain($session->ulid) as $message) {
                switch ($message['t'] ?? null) {
                    case 'a':
                        $attached = true;
                        break;
                    case 'r':
                        $session->forceFill(['cols' => self::cols($message), 'rows' => self::rows($message)]);
                        break;
                    case 'x':
                        $this->end($session, 'Closed before it started.');

                        return;
                    default:
                        $pending[] = $message;
                }
            }
            if ($attached) {
                break;
            }
            if (Date::now()->gte($deadline) || ($maxLoops !== null && ++$loops > $maxLoops)) {
                $this->end($session, 'The browser never connected.', failed: true);

                return;
            }
            usleep(100_000);
        }

        if ($session->server->status !== ServerStatus::Ready) {
            $this->end($session, "{$session->server->name} is not ready.", failed: true);

            return;
        }

        // 2. Open the shell.
        try {
            $this->shell = $this->ssh->openShell($session->server, $session->cols, $session->rows);
        } catch (SshException $e) {
            $this->end($session, $e->getMessage(), failed: true);

            return;
        }

        $session->forceFill(['status' => 'open', 'started_at' => Date::now()])->save();
        $this->audit->record('server.terminal_opened', $session->server, ['session' => $session->ulid], $this->team($session));
        $this->send($session, 'ready');

        // 3. Relay.
        $started = Date::now();
        $touched = $started;
        $lastBeat = $started;
        $lastInput = $started;
        $buffer = '';
        $loops = 0;

        while (true) {
            $messages = [...$pending, ...$this->mailbox->drain($session->ulid)];
            $pending = [];
            foreach ($messages as $message) {
                switch ($message['t'] ?? null) {
                    case 'i':
                        $data = base64_decode((string) ($message['d'] ?? ''), true);
                        if (is_string($data) && $data !== '') {
                            try {
                                $this->shell->write($data);
                            } catch (SshException) {
                                $this->end($session, 'The connection to the server dropped.');

                                return;
                            }
                        }
                        $lastInput = $lastBeat = Date::now();
                        break;
                    case 'r':
                        $this->shell->resize(self::cols($message), self::rows($message));
                        break;
                    case 'h':
                    case 'a':
                        $lastBeat = Date::now();
                        break;
                    case 'x':
                        $this->flush($session, $buffer);
                        $this->end($session, 'Closed.');

                        return;
                }
            }

            $out = $this->shell->read(self::READ_TIMEOUT);
            if ($out === null) {
                $this->flush($session, $buffer);
                $this->end($session, 'The shell exited.');

                return;
            }

            $buffer .= $out;
            // Send right away when output pauses, or in full chunks while it streams.
            if ($buffer !== '' && ($out === '' || strlen($buffer) >= self::CHUNK)) {
                $this->flush($session, $buffer);
            }

            $now = Date::now();
            // A sign of life for TerminalSessionController::expireStale().
            if ($touched->diffInSeconds($now, true) >= 60) {
                $session->touch();
                $touched = $now;
            }
            $reason = match (true) {
                $lastBeat->diffInSeconds($now, true) > self::HEARTBEAT_TIMEOUT_SECONDS => 'The browser tab went away.',
                $lastInput->diffInSeconds($now, true) > self::IDLE_INPUT_SECONDS => 'No input for 30 minutes.',
                $started->diffInSeconds($now, true) > self::MAX_SECONDS => 'Terminals close after 2 hours.',
                default => null,
            };
            if ($reason !== null || ($maxLoops !== null && ++$loops >= $maxLoops)) {
                $this->flush($session, $buffer);
                $this->end($session, $reason ?? 'Closed.');

                return;
            }
        }
    }

    private function flush(TerminalSession $session, string &$buffer): void
    {
        while ($buffer !== '') {
            $chunk = substr($buffer, 0, self::CHUNK);
            $buffer = (string) substr($buffer, self::CHUNK);
            $this->send($session, 'output', $chunk);
        }
    }

    private function send(TerminalSession $session, string $kind, string $data = '', ?string $message = null): void
    {
        LiveUpdate::send(new TerminalOutput($session->ulid, $this->seq++, $kind, base64_encode($data), $message));
    }

    public function end(TerminalSession $session, string $reason, bool $failed = false): void
    {
        $this->shell?->close();
        $this->mailbox->forget($session->ulid);

        $wasOpen = $session->status === 'open';
        $session->forceFill([
            'status' => $failed ? 'failed' : 'closed',
            'ended_at' => Date::now(),
            'end_reason' => mb_substr($reason, 0, 200),
        ])->save();

        if ($wasOpen) {
            $this->audit->record('server.terminal_closed', $session->server, [
                'session' => $session->ulid,
                'seconds' => $session->started_at !== null ? (int) $session->started_at->diffInSeconds(Date::now(), true) : 0,
                'reason' => $reason,
            ], $this->team($session));
        }

        $this->send($session, $failed ? 'error' : 'ended', '', $reason);
    }

    private function team(TerminalSession $session): ?Team
    {
        return Team::query()->find($session->team_id);
    }

    /** @param  array<string, mixed>  $m */
    private static function cols(array $m): int
    {
        return max(20, min(500, (int) ($m['c'] ?? 80)));
    }

    /** @param  array<string, mixed>  $m */
    private static function rows(array $m): int
    {
        return max(5, min(200, (int) ($m['r'] ?? 24)));
    }
}
