<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Exceptions;

use RuntimeException;

/** A provisioning step gave up. The message is shown to the customer as the failure reason. */
final class ProvisioningFailed extends RuntimeException {}
