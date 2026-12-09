<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Testing;

use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Ssh\Data\CommandResult;
use PHPUnit\Framework\Assert;

/** In-memory build machine shell for tests: first matching response wins, default exit 0. */
final class FakeBuildMachineShell implements BuildMachineShell
{
    /** @var list<string> */
    public array $scripts = [];

    /** @var list<array{path: string, contents: string, mode: int}> */
    public array $uploads = [];

    public bool $ready = true;

    /** @var list<int> each runScript's timeout, in order */
    public array $timeouts = [];

    /** @var list<array{pattern: string, result: CommandResult|\Closure}> */
    private array $responses = [];

    private bool $lost = false;

    /** @var list<string> scripts matching these patterns lose the connection */
    private array $losing = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(BuildMachineShell::class, $fake);

        return $fake;
    }

    /** @param  CommandResult|\Closure(string): CommandResult  $result */
    public function respondTo(string $pattern, CommandResult|\Closure $result): self
    {
        $this->responses[] = ['pattern' => $pattern, 'result' => $result];

        return $this;
    }

    public function loseConnection(?string $onScriptMatching = null): self
    {
        if ($onScriptMatching === null) {
            $this->lost = true;
        } else {
            $this->losing[] = $onScriptMatching;
        }

        return $this;
    }

    public function runScript(BuildMachine $machine, string $script, ?callable $onOutput, int $timeout): CommandResult
    {
        $this->guard();
        $this->scripts[] = $script;
        $this->timeouts[] = $timeout;

        foreach ($this->losing as $pattern) {
            if (preg_match($pattern, $script) === 1) {
                throw new BuildMachineLost;
            }
        }

        foreach ($this->responses as $response) {
            if (preg_match($response['pattern'], $script) === 1) {
                $result = $response['result'] instanceof \Closure ? ($response['result'])($script) : $response['result'];
                if ($onOutput !== null && $result->output !== '') {
                    $onOutput($result->output);
                }

                return $result;
            }
        }

        return new CommandResult(0, '', false);
    }

    public function upload(BuildMachine $machine, string $contents, string $path, int $mode = 0600): void
    {
        $this->guard();
        $this->uploads[] = ['path' => $path, 'contents' => $contents, 'mode' => $mode];
    }

    public function isReady(BuildMachine $machine): bool
    {
        return $this->ready && ! $this->lost;
    }

    public function assertRanScriptContaining(string $needle): void
    {
        Assert::assertTrue(
            collect($this->scripts)->contains(fn (string $s) => str_contains($s, $needle)),
            "No build machine script containing [{$needle}] was run.",
        );
    }

    private function guard(): void
    {
        if ($this->lost) {
            throw new BuildMachineLost;
        }
    }
}
