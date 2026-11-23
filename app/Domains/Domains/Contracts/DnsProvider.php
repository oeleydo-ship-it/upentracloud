<?php

declare(strict_types=1);

namespace App\Domains\Domains\Contracts;

use App\Domains\Domains\Exceptions\DnsException;

/** DNS for the platform zone (free app addresses). Customers' own domains are theirs to point. */
interface DnsProvider
{
    /** @throws DnsException */
    public function upsertA(string $name, string $ipv4, bool $proxied = false): void;

    /** @throws DnsException */
    public function delete(string $name): void;
}
