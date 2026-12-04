<?php

declare(strict_types=1);

namespace App\Domains\Providers\Contracts;

use App\Domains\Providers\Exceptions\ProviderException;

/** A provider that can put a server's disk back to one of its own snapshots. */
interface RestoresSnapshots
{
    /**
     * Restores the server from the snapshot it took under $name.
     *
     * @return bool false when the provider no longer has that snapshot
     *
     * @throws ProviderException
     */
    public function restoreSnapshot(string $providerId, string $name): bool;
}
