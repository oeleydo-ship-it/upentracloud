<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Exceptions;

use RuntimeException;

/** Someone asked to cancel a running deployment; the job stops before its next stage. */
final class DeploymentCancelled extends RuntimeException {}
