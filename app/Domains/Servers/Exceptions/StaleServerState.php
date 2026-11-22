<?php

declare(strict_types=1);

namespace App\Domains\Servers\Exceptions;

use Illuminate\Http\RedirectResponse;
use RuntimeException;

/**
 * Someone else changed the server's status first (for example a delete while a
 * provisioning step was running). The caller must stop rather than overwrite it.
 */
final class StaleServerState extends RuntimeException
{
    public const MESSAGE = 'The server changed while this was running. Refresh and try again.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): RedirectResponse
    {
        return back()->withErrors(['server' => self::MESSAGE]);
    }
}
