<?php

declare(strict_types=1);

namespace App\Domains\Applications\Exceptions;

use RuntimeException;

final class DetectionFailed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("Couldn't tell what kind of app this is. Choose the type in the app settings.");
    }
}
