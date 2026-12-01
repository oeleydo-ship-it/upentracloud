<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Contracts;

use App\Domains\Ssh\Exceptions\SshException;

/** A login shell on a PTY (see SshService::openShell). */
interface InteractiveShell
{
    /** @throws SshException */
    public function write(string $data): void;

    /**
     * Output that arrived within $timeout seconds: '' when nothing came, null once the
     * shell has exited or the connection dropped.
     */
    public function read(float $timeout): ?string;

    /** Tell the remote PTY its new size. Best effort. */
    public function resize(int $cols, int $rows): void;

    public function close(): void;
}
