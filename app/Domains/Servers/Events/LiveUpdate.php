<?php

declare(strict_types=1);

namespace App\Domains\Servers\Events;

use Throwable;

/**
 * Live updates to the browser are best-effort: if Reverb is unreachable the
 * failure is reported, but provisioning and status changes carry on (the page
 * also polls while a server is being set up).
 */
final class LiveUpdate
{
    public static function send(object $event): void
    {
        try {
            event($event);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
