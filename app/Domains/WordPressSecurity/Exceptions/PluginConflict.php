<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Activating this plugin would overlap with an active one; needs an explicit confirmation. */
final class PluginConflict extends RuntimeException
{
    /** @param  list<string>  $conflicts  slugs of the overlapping active plugins */
    public function __construct(public readonly array $conflicts, string $message)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage(), 'conflicts' => $this->conflicts], 409);
    }
}
