<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Exceptions;

use RuntimeException;

/** A deployment stopped. The message is customer copy, saved as the failure reason. */
final class DeploymentFailed extends RuntimeException {}
