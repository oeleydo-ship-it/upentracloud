<?php

declare(strict_types=1);

namespace App\Domains\Servers\Testing;

use App\Domains\Servers\Contracts\PortProbe;

/** PortProbe for tests: every port answers until fail() says how it fails. */
final class FakePortProbe implements PortProbe
{
    /** @var list<array{0: string, 1: int}> */
    public array $checked = [];

    private ?string $failure = null;

    public static function install(): self
    {
        $fake = new self;
        app()->instance(PortProbe::class, $fake);

        return $fake;
    }

    public function fail(string $reason): self
    {
        $this->failure = $reason;

        return $this;
    }

    public function succeed(): self
    {
        $this->failure = null;

        return $this;
    }

    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        $this->checked[] = [$host, $port];

        return $this->failure;
    }
}
