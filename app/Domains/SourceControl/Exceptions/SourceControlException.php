<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Exceptions;

use RuntimeException;

/** A Git host call failed. The message is customer copy, safe to show as-is. */
final class SourceControlException extends RuntimeException {}
