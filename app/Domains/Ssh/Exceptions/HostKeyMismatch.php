<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Exceptions;

final class HostKeyMismatch extends SshException
{
    public function __construct()
    {
        parent::__construct("The server's identity changed. Reconnect it from the server page if you rebuilt it.");
    }
}
