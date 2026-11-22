<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Enums;

enum StageStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
