<?php

declare(strict_types=1);

namespace App\Domains\Providers\Exceptions;

final class ProviderRateLimited extends ProviderException
{
    public function __construct(string $message, public readonly int $retryAfter = 30)
    {
        parent::__construct($message);
    }
}
