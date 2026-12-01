<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Contracts;

use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * Talk to a server over SSH (spec §8). `$onOutput` receives output chunks as they arrive.
 * All methods throw SshException when the server can't be reached or authenticated.
 */
interface SshService
{
    /**
     * @param  (callable(string): void)|null  $onOutput
     *
     * @throws SshException
     */
    public function execute(Server $server, string $command, ?callable $onOutput = null, int $timeout = 300): CommandResult;

    /**
     * Upload and run a bash script, then remove it. Runs exclusively per server.
     *
     * @param  (callable(string): void)|null  $onOutput
     *
     * @throws SshException
     */
    public function runScript(Server $server, string $script, ?callable $onOutput = null, int $timeout = 1800): CommandResult;

    /** @throws SshException */
    public function upload(Server $server, string $contents, string $remotePath): void;

    /** @throws SshException */
    public function download(Server $server, string $remotePath): string;

    public function checkConnection(Server $server): bool;

    /**
     * A root login shell on a PTY of the given size (TERM=xterm-256color).
     *
     * @throws SshException
     */
    public function openShell(Server $server, int $cols, int $rows): InteractiveShell;

    /** @throws SshException */
    public function restartService(Server $server, string $service): CommandResult;

    /** @throws SshException */
    public function readLog(Server $server, string $path, int $lines = 200): string;
}
