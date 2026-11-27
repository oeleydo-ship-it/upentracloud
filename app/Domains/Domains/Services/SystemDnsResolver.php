<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Contracts\DnsResolver;

final class SystemDnsResolver implements DnsResolver
{
    public function aRecords(string $hostname): array
    {
        return $this->query($hostname, DNS_A, 'ip');
    }

    public function lookup(string $hostname): array
    {
        return [
            'A' => $this->query($hostname, DNS_A, 'ip'),
            'AAAA' => $this->query($hostname, DNS_AAAA, 'ipv6'),
            'CNAME' => $this->query($hostname, DNS_CNAME, 'target'),
            'TXT' => $this->query($hostname, DNS_TXT, 'txt'),
            'NS' => $this->query($hostname, DNS_NS, 'target'),
        ];
    }

    /** @return list<string> */
    private function query(string $hostname, int $type, string $field): array
    {
        $records = @dns_get_record($hostname, $type);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $r) => is_string($r[$field] ?? null) && $r[$field] !== '' ? $r[$field] : null,
            $records,
        )));
    }
}
