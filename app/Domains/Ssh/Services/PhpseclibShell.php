<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Services;

use App\Domains\Ssh\Contracts\InteractiveShell;
use App\Domains\Ssh\Exceptions\SshException;
use phpseclib3\Common\Functions\Strings;
use phpseclib3\Net\SSH2;
use Throwable;

/** An interactive phpseclib shell channel with a PTY. */
final class PhpseclibShell implements InteractiveShell
{
    private bool $open = true;

    public function __construct(private readonly SSH2 $ssh) {}

    public function write(string $data): void
    {
        if (! $this->open) {
            throw new SshException('The terminal is closed.');
        }

        try {
            $this->ssh->write($data, SSH2::CHANNEL_SHELL);
        } catch (Throwable $e) {
            $this->open = false;
            throw new SshException('The connection dropped: '.$e->getMessage(), previous: $e);
        }
    }

    public function read(float $timeout): ?string
    {
        if (! $this->open) {
            return null;
        }

        try {
            $this->ssh->setTimeout($timeout);
            $data = $this->ssh->read('', SSH2::READ_NEXT, SSH2::CHANNEL_SHELL);
        } catch (Throwable) {
            $this->open = false;

            return null;
        }

        if ($this->ssh->isTimeout()) {
            return is_string($data) ? $data : '';
        }

        if (! is_string($data) || ! $this->ssh->isConnected() || ! $this->ssh->isShellOpen()) {
            // The shell exited (EOF/close) or the link went away; hand back anything that came first.
            $this->open = is_string($data) && $data !== '' && $this->ssh->isShellOpen();

            return is_string($data) && $data !== '' ? $data : null;
        }

        return $data;
    }

    /**
     * phpseclib has no public window-change call, so the SSH "window-change" channel request
     * (RFC 4254 §6.7) is sent through its packet writer. Failures are ignored: the shell keeps
     * working at its old size.
     */
    public function resize(int $cols, int $rows): void
    {
        try {
            (function (int $cols, int $rows): void {
                /** @var SSH2 $this */
                $packet = Strings::packSSH2(
                    'CNsbNNNN',
                    98, // SSH_MSG_CHANNEL_REQUEST
                    $this->server_channels[self::CHANNEL_SHELL],
                    'window-change',
                    false,
                    $cols,
                    $rows,
                    0,
                    0,
                );
                $this->send_binary_packet($packet);
            })->call($this->ssh, $cols, $rows);
        } catch (Throwable) {
            // keep the old size
        }
    }

    public function close(): void
    {
        $this->open = false;

        try {
            $this->ssh->disconnect();
        } catch (Throwable) {
            // already gone
        }
    }
}
