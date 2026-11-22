<?php

declare(strict_types=1);

namespace App\Domains\Domains\Drivers;

use App\Domains\Domains\Contracts\DnsProvider;

/** Keeps records in memory. Used without a Cloudflare token (local, tests). */
final class FakeDns implements DnsProvider
{
    /** @var array<string, string> name => ipv4 */
    public array $records = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(DnsProvider::class, $fake);

        return $fake;
    }

    public function upsertA(string $name, string $ipv4): void
    {
        $this->records[$name] = $ipv4;
    }

    public function delete(string $name): void
    {
        unset($this->records[$name]);
    }
}
