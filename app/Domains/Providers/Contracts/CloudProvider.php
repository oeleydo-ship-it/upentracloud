<?php

declare(strict_types=1);

namespace App\Domains\Providers\Contracts;

use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Data\ProviderMetrics;
use App\Domains\Providers\Data\ProviderRegion;
use App\Domains\Providers\Data\ProviderServer;
use App\Domains\Providers\Data\ProviderSize;
use App\Domains\Providers\Exceptions\ProviderException;
use Illuminate\Support\Collection;

/**
 * One cloud provider API (spec §6). Every driver implements the same contract.
 * Methods throw ProviderException (or ProviderRateLimited) on API failure.
 */
interface CloudProvider
{
    /** @throws ProviderException */
    public function createServer(CreateServerData $data): ProviderServer;

    /**
     * The server carrying this Upentra label/tag, if one exists. Used before creating
     * so a create that failed after the provider made the VM is adopted, not repeated.
     *
     * @throws ProviderException
     */
    public function findByLabel(string $key, string $value): ?ProviderServer;

    /**
     * Every server carrying this Upentra label/tag (build machines, for the reaper).
     *
     * @return Collection<int, ProviderServer>
     *
     * @throws ProviderException
     */
    public function listByLabel(string $key, string $value): Collection;

    /** @throws ProviderException */
    public function deleteServer(string $providerId): void;

    /** @throws ProviderException */
    public function powerOn(string $providerId): void;

    /** @throws ProviderException */
    public function powerOff(string $providerId): void;

    /** @throws ProviderException */
    public function reboot(string $providerId): void;

    /** @throws ProviderException */
    public function resize(string $providerId, string $size): void;

    /** @throws ProviderException */
    public function snapshot(string $providerId, string $name): void;

    /** @throws ProviderException */
    public function getMetrics(string $providerId): ProviderMetrics;

    /** @throws ProviderException */
    public function getServer(string $providerId): ProviderServer;

    /**
     * @return Collection<int, ProviderRegion>
     *
     * @throws ProviderException
     */
    public function listRegions(): Collection;

    /**
     * @return Collection<int, ProviderSize>
     *
     * @throws ProviderException
     */
    public function listSizes(): Collection;

    /** @throws ProviderException */
    public function uploadSshKey(string $name, string $publicKey): string;

    public function validateCredentials(): bool;
}
