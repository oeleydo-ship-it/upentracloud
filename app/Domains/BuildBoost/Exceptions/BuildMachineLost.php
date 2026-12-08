<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Exceptions;

use RuntimeException;

/** The SSH connection to a build machine failed or dropped. The message is customer copy. */
final class BuildMachineLost extends RuntimeException
{
    public const MESSAGE = 'Lost the connection to the build machine. Nothing was charged for it. Deploy again.';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
