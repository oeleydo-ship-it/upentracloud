<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Testing;

use App\Domains\Ssh\Contracts\InteractiveShell;

/**
 * A scripted shell for tests: `read()` hands out `$output` chunks in order, then '' (or
 * null once `exitAfterOutput` is set and the chunks are gone). Writes and resizes are kept.
 */
final class FakeShell implements InteractiveShell
{
    /** @var list<string> */
    public array $output = [];

    /** @var list<string> */
    public array $written = [];

    /** @var list<array{0: int, 1: int}> */
    public array $resizes = [];

    public bool $exitAfterOutput = false;

    public bool $closed = false;

    /** Called on every read, e.g. to move a test clock. */
    public ?\Closure $onRead = null;

    public function __construct(public int $cols, public int $rows) {}

    public function write(string $data): void
    {
        $this->written[] = $data;
    }

    public function read(float $timeout): ?string
    {
        if ($this->onRead !== null) {
            ($this->onRead)();
        }
        if ($this->closed) {
            return null;
        }
        if ($this->output !== []) {
            return array_shift($this->output);
        }

        return $this->exitAfterOutput ? null : '';
    }

    public function resize(int $cols, int $rows): void
    {
        $this->resizes[] = [$cols, $rows];
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
