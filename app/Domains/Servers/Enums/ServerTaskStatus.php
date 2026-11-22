<?php

declare(strict_types=1);

namespace App\Domains\Servers\Enums;

enum ServerTaskStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Finished = 'finished';
    case Failed = 'failed';
    case TimedOut = 'timed_out';
}
