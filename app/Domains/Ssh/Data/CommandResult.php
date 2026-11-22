<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Data;

final readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
        public bool $timedOut,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut;
    }
}
