<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Contracts\DnsResolver;

/** Test double: answers lookups from a fixed table. */
final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>> */
    private array $records = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(DnsResolver::class, $fake);

        return $fake;
    }

    /** @param  list<string>  $ips */
    public function set(string $hostname, array $ips): self
    {
        $this->records[$hostname] = $ips;

        return $this;
    }

    public function aRecords(string $hostname): array
    {
        return $this->records[$hostname] ?? [];
    }
}
