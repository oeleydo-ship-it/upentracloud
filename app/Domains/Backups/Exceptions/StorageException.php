<?php

declare(strict_types=1);

namespace App\Domains\Backups\Exceptions;

use RuntimeException;

/** A backup destination refused a request or couldn't be reached. Messages are safe to show. */
final class StorageException extends RuntimeException {}
