<?php

declare(strict_types=1);

namespace App\Domains\Servers\Testing;

use App\Domains\Servers\Contracts\PortProbe;

/**
 * PortProbe for tests: every port answers (without SSH) until fail() says how ports fail;
 * answer() makes one port answer as SSH with a host key, whatever fail() says.
 */
final class FakePortProbe implements PortProbe
{
    /** @var list<array{0: string, 1: int}> */
    public array $checked = [];

    private ?string $failure = null;

    /** @var array<int, string> port => host key fingerprint */
    private array $answers = [];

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

    public function answer(int $port, string $fingerprint): self
    {
        $this->answers[$port] = $fingerprint;

        return $this;
    }

    public function check(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        $this->checked[] = [$host, $port];

        return isset($this->answers[$port]) ? null : $this->failure;
    }

    public function checkMany(string $host, array $ports, int $timeoutSeconds = 3): array
    {
        $results = [];

        foreach ($ports as $port) {
            $results[$port] = isset($this->answers[$port]) ? null : $this->failure;
        }

        return $results;
    }

    public function hostKey(string $host, int $port, int $timeoutSeconds = 5): ?string
    {
        return $this->answers[$port] ?? null;
    }
}
