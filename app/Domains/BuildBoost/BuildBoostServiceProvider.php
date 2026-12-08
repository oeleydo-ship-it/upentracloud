<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost;

use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Services\PhpseclibBuildMachineShell;
use App\Domains\Shared\DomainServiceProvider;

final class BuildBoostServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        BuildMachineShell::class => PhpseclibBuildMachineShell::class,
    ];
}
