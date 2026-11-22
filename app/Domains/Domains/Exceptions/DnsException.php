<?php

declare(strict_types=1);

namespace App\Domains\Domains\Exceptions;

use RuntimeException;

/** A DNS provider call failed. The message is customer copy. */
final class DnsException extends RuntimeException {}
