<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Enums;

/** How a build machine's run ended; decides whether its minutes are billed. */
enum BuildMachineOutcome: string
{
    case Succeeded = 'succeeded';
    case BuildFailed = 'build_failed';
    case Cancelled = 'cancelled';
    case TimedOut = 'timed_out';
    case BootFailed = 'boot_failed';
    case MachineLost = 'machine_lost';
    case TransferFailed = 'transfer_failed';
    case Reaped = 'reaped';
    /** Cloning on the machine failed: the server already cloned this commit, so it's on our side. */
    case SetupFailed = 'setup_failed';
    /** Cancelled before the machine was ready. */
    case CancelledEarly = 'cancelled_early';

    /** The machine did the customer's work; anything else failed on our side and is free. */
    public function charged(): bool
    {
        return in_array($this, [self::Succeeded, self::BuildFailed, self::Cancelled, self::TimedOut], true);
    }
}
