<?php

declare(strict_types=1);

namespace App\Domains\Servers\Tools;

use RuntimeException;

/** A file operation was refused or failed; the message is safe to show. */
final class FileException extends RuntimeException {}
