<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Exceptions;

use RuntimeException;

/** The Wordfence feed couldn't be downloaded or read; the message is safe to show admins. */
final class WordfenceFeedFailed extends RuntimeException {}
