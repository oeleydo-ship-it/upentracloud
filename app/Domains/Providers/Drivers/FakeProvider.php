<?php

declare(strict_types=1);

namespace App\Domains\Providers\Drivers;

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Contracts\RestoresSnapshots;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Data\ProviderMetrics;
use App\Domains\Providers\Data\ProviderRegion;
use App\Domains\Providers\Data\ProviderServer;
use App\Domains\Providers\Data\ProviderSize;
use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * In-memory provider for local development and tests. Bound as a container
 * singleton so jobs and requests in one process share its state.
 * A new server reports Provisioning until it is polled once, then Active.
 */
final class FakeProvider implements CloudProvider, RestoresSnapshots
{
    public const IPV4 = '203.0.113.10';

    /** @var array<string, array{status: ProviderServerStatus, polls: int, data: CreateServerData, created: CarbonImmutable}> */
    private array $servers = [];

    private ?ProviderException $nextCreateFailure = null;

    /** @var (callable(): void)|null runs while a create is "in flight" (tests) */
    private $duringCreate = null;

    private int $createCalls = 0;

    private ?ProviderException $failAfterCreate = null;

    /** @var list<string> e.g. "reboot:{id}" */
    private array $actions = [];

    public function failNextCreate(ProviderException $exception): void
    {
        $this->nextCreateFailure = $exception;
    }

    /** Run a callback while the next create is in flight (simulates concurrent changes). */
    public function duringCreate(callable $callback): void
    {
        $this->duringCreate = $callback;
    }

    /** The next create makes the VM, then fails anyway (like a 504 after the provider accepted it). */
    public function createButFail(ProviderException $exception): void
    {
        $this->failAfterCreate = $exception;
    }

    public function lastName(): ?string
    {
        $last = end($this->servers);

        return $last === false ? null : $last['data']->name;
    }

    public function findByLabel(string $key, string $value): ?ProviderServer
    {
        foreach ($this->servers as $id => $server) {
            if (($server['data']->labels[$key] ?? null) === $value) {
                return new ProviderServer($id, $server['status']);
            }
        }

        return null;
    }

    public function listByLabel(string $key, string $value): Collection
    {
        return collect($this->servers)
            ->filter(fn (array $server) => ($server['data']->labels[$key] ?? null) === $value)
            ->map(fn (array $server, string $id) => new ProviderServer($id, $server['status'], name: $server['data']->name, createdAt: $server['created']))
            ->values();
    }

    /** The image slug sent with the most recent create, or null for the default. */
    public function lastImage(): ?string
    {
        $last = end($this->servers);

        return $last === false ? null : $last['data']->image;
    }

    /** The create data of the most recent create (tests). */
    public function lastCreate(): ?CreateServerData
    {
        $last = end($this->servers);

        return $last === false ? null : $last['data'];
    }

    public function serverCount(): int
    {
        return count($this->servers);
    }

    public function createCalls(): int
    {
        return $this->createCalls;
    }

    /** @return list<string> */
    public function actions(): array
    {
        return $this->actions;
    }

    /** The cloud-init user data sent with the most recent create. */
    public function lastUserData(): ?string
    {
        $last = end($this->servers);

        return $last === false ? null : $last['data']->userData;
    }

    public function createServer(CreateServerData $data): ProviderServer
    {
        $this->createCalls++;

        if ($this->nextCreateFailure !== null) {
            $failure = $this->nextCreateFailure;
            $this->nextCreateFailure = null;

            throw $failure;
        }

        $id = (string) Str::uuid();
        $this->servers[$id] = ['status' => ProviderServerStatus::Provisioning, 'polls' => 0, 'data' => $data, 'created' => CarbonImmutable::now()];

        if ($this->failAfterCreate !== null) {
            $failure = $this->failAfterCreate;
            $this->failAfterCreate = null;

            throw $failure;
        }

        if ($this->duringCreate !== null) {
            $callback = $this->duringCreate;
            $this->duringCreate = null;
            $callback();
        }

        return new ProviderServer($id, ProviderServerStatus::Provisioning);
    }

    public function getServer(string $providerId): ProviderServer
    {
        $server = $this->find($providerId);

        if ($server['status'] === ProviderServerStatus::Provisioning) {
            $server['status'] = ProviderServerStatus::Active;
        }

        $server['polls']++;
        $this->servers[$providerId] = $server;

        // After its first poll a fake server always has its addresses.
        return new ProviderServer($providerId, $server['status'], self::IPV4, '2001:db8::10');
    }

    public function deleteServer(string $providerId): void
    {
        $this->find($providerId);
        unset($this->servers[$providerId]);
        $this->actions[] = "delete:{$providerId}";
    }

    public function powerOn(string $providerId): void
    {
        $this->setStatus($providerId, ProviderServerStatus::Active);
        $this->actions[] = "power_on:{$providerId}";
    }

    public function powerOff(string $providerId): void
    {
        $this->setStatus($providerId, ProviderServerStatus::Off);
        $this->actions[] = "power_off:{$providerId}";
    }

    public function reboot(string $providerId): void
    {
        $this->setStatus($providerId, ProviderServerStatus::Active);
        $this->actions[] = "reboot:{$providerId}";
    }

    public function resize(string $providerId, string $size): void
    {
        $this->find($providerId);
    }

    public function snapshot(string $providerId, string $name): void
    {
        $this->find($providerId);
        $this->actions[] = "snapshot:{$providerId}:{$name}";
    }

    public function restoreSnapshot(string $providerId, string $name): bool
    {
        $this->find($providerId);
        $this->actions[] = "restore:{$providerId}:{$name}";

        return true;
    }

    public function getMetrics(string $providerId): ProviderMetrics
    {
        $this->find($providerId);

        return new ProviderMetrics(12.5, 512);
    }

    public function listRegions(): Collection
    {
        return collect([
            new ProviderRegion('fake-1', 'Fake region one', true),
            new ProviderRegion('fake-2', 'Fake region two', true),
        ]);
    }

    public function listSizes(): Collection
    {
        return collect([
            new ProviderSize('small', '1 vCPU · 1 GB', 1, 1024, 25, '0.00744', '5.00', 'USD', ['fake-1', 'fake-2']),
            new ProviderSize('medium', '2 vCPU · 4 GB', 2, 4096, 80, '0.03571', '24.00', 'USD', ['fake-1', 'fake-2']),
        ]);
    }

    public function uploadSshKey(string $name, string $publicKey): string
    {
        return 'fake-key-'.substr(hash('sha256', $publicKey), 0, 8);
    }

    public function validateCredentials(): bool
    {
        return true;
    }

    /**
     * @return array{status: ProviderServerStatus, polls: int, data: CreateServerData, created: CarbonImmutable}
     */
    private function find(string $providerId): array
    {
        return $this->servers[$providerId] ?? throw new ProviderServerNotFound('That server no longer exists at the provider.');
    }

    private function setStatus(string $providerId, ProviderServerStatus $status): void
    {
        $server = $this->find($providerId);
        $server['status'] = $status;
        $this->servers[$providerId] = $server;
    }
}
