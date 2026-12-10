<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A scan or plugin change is already queued or running for this app. */
final class ScanAlreadyRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A scan or plugin change is already running for this app. Wait for it to finish.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage()], 409);
    }
}
