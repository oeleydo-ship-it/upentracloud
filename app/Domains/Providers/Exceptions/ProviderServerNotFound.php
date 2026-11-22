<?php

declare(strict_types=1);

namespace App\Domains\Providers\Exceptions;

/** The provider no longer has this server (already deleted outside Upentra, or never created). */
final class ProviderServerNotFound extends ProviderException {}
