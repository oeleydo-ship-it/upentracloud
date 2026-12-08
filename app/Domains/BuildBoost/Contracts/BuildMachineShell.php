<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Contracts;

use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Ssh\Data\CommandResult;

/** SSH to a build machine as root with its one-off key. Every transport failure is BuildMachineLost. */
interface BuildMachineShell
{
    /** @throws BuildMachineLost */
    public function runScript(BuildMachine $machine, string $script, ?callable $onOutput, int $timeout): CommandResult;

    /** @throws BuildMachineLost */
    public function upload(BuildMachine $machine, string $contents, string $path, int $mode = 0600): void;

    /** Whether cloud-init finished (the ready marker exists). Connection errors mean not yet. */
    public function isReady(BuildMachine $machine): bool;
}
