<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Testing;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\InteractiveShell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use PHPUnit\Framework\Assert;

/**
 * In-memory SshService for tests. Records what would have run and replays
 * scripted results (first matching regex wins; default: exit 0, no output).
 */
final class FakeSshService implements SshService
{
    /** @var list<array{server: int, command: string}> */
    public array $commands = [];

    /** @var list<array{server: int, script: string}> */
    public array $scripts = [];

    /** @var array<string, string> path => contents */
    public array $files = [];

    /** @var list<array{pattern: string, result: CommandResult}> */
    private array $responses = [];

    /** Thrown on every connection, e.g. a refused key. */
    private ?SshException $connectFailure = null;

    /** Why connections fail, or null while they succeed. */
    private ?string $unreachable = null;

    /** @var list<string> scripts matching these patterns lose the connection */
    private array $dropping = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(SshService::class, $fake);

        return $fake;
    }

    public function respondTo(string $pattern, CommandResult $result): self
    {
        $this->responses[] = ['pattern' => $pattern, 'result' => $result];

        return $this;
    }

    /** Forget canned responses: every command succeeds with no output again. */
    public function clearResponses(): self
    {
        $this->responses = [];

        return $this;
    }

    /** Scripts matching $pattern throw an SshException, as if the connection dropped mid-run. */
    public function failScriptsMatching(string $pattern): self
    {
        $this->dropping[] = $pattern;

        return $this;
    }

    public function throwOnConnect(SshException $e): self
    {
        $this->connectFailure = $e;

        return $this;
    }

    /** @param  SshUnreachable::*  $reason */
    public function failConnections(string $reason = SshUnreachable::TIMEOUT): self
    {
        $this->unreachable = $reason;

        return $this;
    }

    public function execute(Server $server, string $command, ?callable $onOutput = null, int $timeout = 300): CommandResult
    {
        $this->guard($server);
        $this->commands[] = ['server' => $server->id, 'command' => $command];

        return $this->respond($command, $onOutput);
    }

    public function runScript(Server $server, string $script, ?callable $onOutput = null, int $timeout = 1800): CommandResult
    {
        $this->guard($server);
        $script = self::expand($script);
        $this->scripts[] = ['server' => $server->id, 'script' => $script];

        foreach ($this->dropping as $pattern) {
            if (preg_match($pattern, $script) === 1) {
                throw new SshException("The connection to {$server->ipv4} dropped.");
            }
        }

        return $this->respond($script, $onOutput);
    }

    /**
     * Scripts wrapped by ScriptRenderer::renderAsUser carry their body base64-encoded;
     * append the decoded body so patterns and assertions see the real commands.
     */
    private static function expand(string $script): string
    {
        if (preg_match_all("/printf '%s' '([A-Za-z0-9+\/=]+)' \| base64 -d/", $script, $matches) > 0) {
            foreach ($matches[1] as $encoded) {
                $script .= '
'.base64_decode($encoded, true);
            }
        }

        return $script;
    }

    public function upload(Server $server, string $contents, string $remotePath): void
    {
        $this->guard($server);
        $this->files[$remotePath] = $contents;
    }

    public function download(Server $server, string $remotePath): string
    {
        $this->guard($server);

        return $this->files[$remotePath] ?? throw new SshException("Couldn't read {$remotePath} on the server.");
    }

    public function checkConnection(Server $server): bool
    {
        return $this->unreachable === null;
    }

    /** @var list<FakeShell> shells opened so far */
    public array $shells = [];

    /** @var list<string> what the next shells print, chunk by chunk */
    public array $shellOutput = [];

    /** Whether the next shells exit once their output is read. */
    public bool $shellExits = false;

    /** Called on every read of the next shells. */
    public ?\Closure $onShellRead = null;

    public function openShell(Server $server, int $cols, int $rows): InteractiveShell
    {
        $this->guard($server);
        $shell = new FakeShell($cols, $rows);
        $shell->output = $this->shellOutput;
        $shell->exitAfterOutput = $this->shellExits;
        $shell->onRead = $this->onShellRead;
        $this->shells[] = $shell;

        return $shell;
    }

    public function restartService(Server $server, string $service): CommandResult
    {
        return $this->execute($server, 'systemctl restart '.Shell::quote($service));
    }

    public function readLog(Server $server, string $path, int $lines = 200): string
    {
        return $this->execute($server, "tail -n {$lines} ".Shell::quote($path))->output;
    }

    public function assertRan(string $needle): void
    {
        Assert::assertTrue(
            collect($this->commands)->contains(fn (array $c) => str_contains($c['command'], $needle)),
            "No command containing [{$needle}] was run.",
        );
    }

    public function assertRanScriptContaining(string $needle): void
    {
        Assert::assertTrue(
            collect($this->scripts)->contains(fn (array $s) => str_contains($s['script'], $needle)),
            "No script containing [{$needle}] was run.",
        );
    }

    private function guard(Server $server): void
    {
        if ($this->connectFailure !== null) {
            throw $this->connectFailure;
        }

        if ($this->unreachable !== null) {
            throw new SshUnreachable((string) $server->ipv4, $server->ssh_port, $this->unreachable);
        }
    }

    private function respond(string $input, ?callable $onOutput): CommandResult
    {
        foreach ($this->responses as $response) {
            if (preg_match($response['pattern'], $input) === 1) {
                if ($onOutput !== null && $response['result']->output !== '') {
                    $onOutput($response['result']->output);
                }

                return $response['result'];
            }
        }

        return new CommandResult(0, '', false);
    }
}
