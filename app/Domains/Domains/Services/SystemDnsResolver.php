<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Contracts\DnsResolver;

final class SystemDnsResolver implements DnsResolver
{
    public function aRecords(string $hostname): array
    {
        $records = @dns_get_record($hostname, DNS_A);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(fn (array $r) => is_string($r['ip'] ?? null) ? $r['ip'] : null, $records)));
    }
}
