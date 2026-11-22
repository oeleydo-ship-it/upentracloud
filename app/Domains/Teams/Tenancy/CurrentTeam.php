<?php

declare(strict_types=1);

namespace App\Domains\Teams\Tenancy;

use App\Domains\Teams\Models\Team;

/**
 * The team the current request (or job) acts for. Bound scoped, so it
 * resets between requests and queued jobs.
 */
final class CurrentTeam
{
    private ?Team $team = null;

    private bool $bypassed = false;

    public function set(?Team $team): void
    {
        $this->team = $team;
    }

    public function get(): ?Team
    {
        return $this->team;
    }

    public function id(): ?int
    {
        return $this->bypassed ? null : $this->team?->id;
    }

    public function isBypassed(): bool
    {
        return $this->bypassed;
    }

    /**
     * Run a callback with team scoping switched off (admin tools, jobs, seeding).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function bypass(callable $callback): mixed
    {
        $previous = $this->bypassed;
        $this->bypassed = true;

        try {
            return $callback();
        } finally {
            $this->bypassed = $previous;
        }
    }
}
