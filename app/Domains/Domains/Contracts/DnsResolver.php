<?php

declare(strict_types=1);

namespace App\Domains\Domains\Contracts;

/** Public DNS lookups, used to check a customer pointed their domain at the server. */
interface DnsResolver
{
    /** @return list<string> IPv4 addresses of the host's A records */
    public function aRecords(string $hostname): array;
}
