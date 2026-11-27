<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Contracts\DnsResolver;

/** Test double: answers lookups from a fixed table. */
final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>> */
    private array $records = [];

    /**
     * @var array<string, array{
     *     A?: list<string>,
     *     AAAA?: list<string>,
     *     CNAME?: list<string>,
     *     TXT?: list<string>,
     *     NS?: list<string>,
     * }>
     */
    private array $fullRecords = [];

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

    /**
     * @param  array{
     *     A?: list<string>,
     *     AAAA?: list<string>,
     *     CNAME?: list<string>,
     *     TXT?: list<string>,
     *     NS?: list<string>,
     * }  $records
     */
    public function setRecords(string $hostname, array $records): self
    {
        $this->fullRecords[$hostname] = $records;
        if (array_key_exists('A', $records)) {
            $this->records[$hostname] = $records['A'];
        }

        return $this;
    }

    public function aRecords(string $hostname): array
    {
        return $this->records[$hostname] ?? [];
    }

    public function lookup(string $hostname): array
    {
        $custom = $this->fullRecords[$hostname] ?? [];

        return [
            'A' => $custom['A'] ?? $this->aRecords($hostname),
            'AAAA' => $custom['AAAA'] ?? [],
            'CNAME' => $custom['CNAME'] ?? [],
            'TXT' => $custom['TXT'] ?? [],
            'NS' => $custom['NS'] ?? [],
        ];
    }
}
