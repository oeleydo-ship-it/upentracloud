<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Exceptions;

use RuntimeException;

/** Another process changed the deployment's status first (e.g. it was cancelled). */
final class StaleDeploymentState extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The deployment changed while this was running.');
    }
}
