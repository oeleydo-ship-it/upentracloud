<?php

declare(strict_types=1);

namespace App\Domains\Providers\Drivers;

use Carbon\CarbonImmutable;
use App\Domains\Providers\Contracts\RestoresSnapshots;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Data\ProviderMetrics;
use App\Domains\Providers\Data\ProviderRegion;
use App\Domains\Providers\Data\ProviderServer;
use App\Domains\Providers\Data\ProviderSize;
use App\Domains\Providers\Enums\ProviderServerStatus;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;

/** Hetzner Cloud API v1. Prices are gross (incl. VAT) in EUR. */
final class HetznerProvider extends HttpCloudProvider implements RestoresSnapshots
{
    public const IMAGE = 'ubuntu-24.04';

    protected function baseUrl(): string
    {
        return 'https://api.hetzner.cloud/v1';
    }

    protected function label(): string
    {
        return 'Hetzner Cloud';
    }

    public function createServer(CreateServerData $data): ProviderServer
    {
        $payload = [
            'name' => $data->name,
            'server_type' => $data->size,
            'location' => $data->region,
            'image' => $data->image ?? self::IMAGE,
            'user_data' => $data->userData,
            'labels' => ['managed_by' => 'upentra', ...$data->labels],
        ];

        if ($data->publicKey !== null) {
            $keyId = $this->ensureSshKey($data->name, $data->publicKey);
            if ($keyId !== null) {
                $payload['ssh_keys'] = [$keyId];
            }
        }

        $json = $this->send('POST', '/servers', $payload);

        return $this->toServer($json['server'] ?? []);
    }

    private function ensureSshKey(string $name, string $publicKey): ?int
    {
        $fingerprint = self::md5Fingerprint($publicKey);

        if ($fingerprint !== null) {
            try {
                /** @var list<array{id?: int}> $existing */
                $existing = $this->send('GET', '/ssh_keys', ['fingerprint' => $fingerprint])['ssh_keys'] ?? [];
                if (isset($existing[0]['id'])) {
                    return $existing[0]['id'];
                }
            } catch (\Throwable) {
                // Create below.
            }
        }

        try {
            $created = $this->send('POST', '/ssh_keys', [
                'name' => "upentra-{$name}",
                'public_key' => trim($publicKey),
            ])['ssh_key']['id'] ?? null;

            return is_int($created) ? $created : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function md5Fingerprint(string $publicKey): ?string
    {
        $parts = preg_split('/\s+/', trim($publicKey));
        if (! is_array($parts) || ! isset($parts[1])) {
            return null;
        }

        $blob = base64_decode($parts[1], true);
        if (! is_string($blob) || $blob === '') {
            return null;
        }

        return implode(':', str_split(md5($blob), 2));
    }

    public function findByLabel(string $key, string $value): ?ProviderServer
    {
        /** @var list<array<string, mixed>> $servers */
        $servers = $this->send('GET', '/servers', ['label_selector' => "{$key}=={$value}", 'per_page' => 1])['servers'] ?? [];

        return $servers === [] ? null : $this->toServer($servers[0]);
    }

    public function listByLabel(string $key, string $value): Collection
    {
        /** @var list<array<string, mixed>> $servers */
        $servers = $this->send('GET', '/servers', ['label_selector' => "{$key}=={$value}", 'per_page' => 50])['servers'] ?? [];

        return collect($servers)->map(fn (array $server) => $this->toServer($server))->values();
    }

    public function getServer(string $providerId): ProviderServer
    {
        return $this->toServer($this->send('GET', "/servers/{$providerId}")['server'] ?? []);
    }

    public function deleteServer(string $providerId): void
    {
        $this->send('DELETE', "/servers/{$providerId}");
    }

    public function powerOn(string $providerId): void
    {
        $this->send('POST', "/servers/{$providerId}/actions/poweron");
    }

    public function powerOff(string $providerId): void
    {
        $this->send('POST', "/servers/{$providerId}/actions/poweroff");
    }

    public function reboot(string $providerId): void
    {
        $this->send('POST', "/servers/{$providerId}/actions/reboot");
    }

    public function resize(string $providerId, string $size): void
    {
        $this->send('POST', "/servers/{$providerId}/actions/change_type", ['server_type' => $size, 'upgrade_disk' => false]);
    }

    public function snapshot(string $providerId, string $name): void
    {
        $this->send('POST', "/servers/{$providerId}/actions/create_image", ['type' => 'snapshot', 'description' => $name]);
    }

    /** Rebuilds the server from the newest snapshot it took with this description. */
    public function restoreSnapshot(string $providerId, string $name): bool
    {
        /** @var list<array{id: int|string, description?: string|null, created_from?: array{id?: int|string}|null}> $images */
        $images = $this->send('GET', '/images', ['type' => 'snapshot', 'sort' => 'created:desc', 'per_page' => 50])['images'] ?? [];

        $image = collect($images)->first(fn (array $i): bool => ($i['description'] ?? null) === $name
            && (string) ($i['created_from']['id'] ?? '') === $providerId);

        if ($image === null) {
            return false;
        }

        // The response may carry a new root password; it's deliberately discarded.
        $this->send('POST', "/servers/{$providerId}/actions/rebuild", ['image' => (string) $image['id']]);

        return true;
    }

    public function getMetrics(string $providerId): ProviderMetrics
    {
        return new ProviderMetrics;
    }

    public function listRegions(): Collection
    {
        /** @var list<array{name: string, city: string, description: string}> $locations */
        $locations = $this->send('GET', '/locations', ['per_page' => 50])['locations'] ?? [];

        return collect($locations)
            ->map(fn (array $l) => new ProviderRegion($l['name'], "{$l['city']} ({$l['name']})", true))
            ->values();
    }

    public function listSizes(): Collection
    {
        /** @var list<array<string, mixed>> $types */
        $types = $this->send('GET', '/server_types', ['per_page' => 50])['server_types'] ?? [];

        return collect($types)->map(function (array $t): ProviderSize {
            /** @var list<array{location: string, price_hourly: array{gross: string}, price_monthly: array{gross: string}}> $prices */
            $prices = $t['prices'] ?? [];
            $first = $prices[0] ?? ['price_hourly' => ['gross' => '0'], 'price_monthly' => ['gross' => '0']];
            $memoryMb = (int) round(((float) $t['memory']) * 1024);

            return new ProviderSize(
                slug: (string) $t['name'],
                name: sprintf('%d vCPU · %s GB', $t['cores'], rtrim(rtrim(number_format((float) $t['memory'], 1), '0'), '.')),
                cpus: (int) $t['cores'],
                memoryMb: $memoryMb,
                diskGb: (int) $t['disk'],
                priceHourly: self::decimal($first['price_hourly']['gross'], 5),
                priceMonthly: self::decimal($first['price_monthly']['gross'], 2),
                currency: 'EUR',
                regions: array_map(fn (array $p) => $p['location'], $prices),
                available: ! ($t['deprecated'] ?? false),
            );
        })->values();
    }

    public function uploadSshKey(string $name, string $publicKey): string
    {
        $json = $this->send('POST', '/ssh_keys', ['name' => $name, 'public_key' => $publicKey]);

        return (string) ($json['ssh_key']['id'] ?? '');
    }

    public function validateCredentials(): bool
    {
        return $this->http()->get('/servers', ['per_page' => 1])->successful();
    }

    protected function retryAfter(Response $response): int
    {
        $reset = $response->header('RateLimit-Reset');

        return is_numeric($reset) ? max(1, (int) $reset - now()->getTimestamp()) : parent::retryAfter($response);
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private function toServer(array $server): ProviderServer
    {
        /** @var array{ipv4?: array{ip?: string}|null, ipv6?: array{ip?: string}|null} $net */
        $net = $server['public_net'] ?? [];
        $v6Network = $net['ipv6']['ip'] ?? null;

        return new ProviderServer(
            id: (string) ($server['id'] ?? ''),
            status: match ($server['status'] ?? null) {
                'initializing', 'starting' => ProviderServerStatus::Provisioning,
                'running' => ProviderServerStatus::Active,
                'off', 'stopping' => ProviderServerStatus::Off,
                default => ProviderServerStatus::Unknown,
            },
            ipv4: $net['ipv4']['ip'] ?? null,
            // Hetzner assigns a /64; the server answers on the network's ::1.
            ipv6: is_string($v6Network) ? explode('/', $v6Network)[0].'1' : null,
            name: isset($server['name']) ? (string) $server['name'] : null,
            createdAt: isset($server['created']) ? CarbonImmutable::parse((string) $server['created']) : null,
        );
    }
}
