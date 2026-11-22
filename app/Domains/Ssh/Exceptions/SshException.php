<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Exceptions;

use RuntimeException;

/** Connecting or talking to a server over SSH failed. Messages are customer-readable. */
class SshException extends RuntimeException {}
