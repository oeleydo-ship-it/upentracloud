<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Exceptions;

use RuntimeException;

/** WP-CLI couldn't list the site's versions; the message is safe to show. */
final class InventoryFailed extends RuntimeException {}
