<?php

declare(strict_types=1);

namespace App\Domains\Ssh;

use App\Domains\Shared\DomainServiceProvider;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Services\PhpseclibSshService;

final class SshServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        SshService::class => PhpseclibSshService::class,
    ];
}
