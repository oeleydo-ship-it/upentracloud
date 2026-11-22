<?php

declare(strict_types=1);

namespace App\Domains\Providers\Exceptions;

use RuntimeException;

/**
 * A provider API call failed. Messages are written for the customer and must
 * never contain credentials.
 */
class ProviderException extends RuntimeException {}
