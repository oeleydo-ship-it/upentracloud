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

/** DigitalOcean API v2 (droplets). */
final class DigitalOceanProvider extends HttpCloudProvider implements RestoresSnapshots
{
    public const IMAGE = 'ubuntu-24-04-x64';

    protected function baseUrl(): string
    {
        return 'https://api.digitalocean.com/v2';
    }

    protected function label(): string
    {
        return 'DigitalOcean';
    }

    protected function tokenRejectedMessage(): string
    {
        return 'The DigitalOcean token was rejected. Check it has read and write scope.';
    }

    public function createServer(CreateServerData $data): ProviderServer
    {
        $payload = [
            'name' => $data->name,
            'region' => $data->region,
            'size' => $data->size,
            'image' => $data->image ?? self::IMAGE,
            'user_data' => $data->userData,
            'tags' => ['upentra', ...array_map(fn (string $k, string $v) => "{$k}-{$v}", array_keys($data->labels), array_values($data->labels))],
            'ipv6' => true,
        ];

        if ($data->publicKey !== null) {
            $keyId = $this->ensureSshKey($data->name, $data->publicKey);
            if ($keyId !== null) {
                $payload['ssh_keys'] = [$keyId];
            }
        }

        $json = $this->send('POST', '/droplets', $payload);

        return $this->toServer($json['droplet'] ?? []);
    }

    private function ensureSshKey(string $name, string $publicKey): int|string|null
    {
        $fingerprint = self::md5Fingerprint($publicKey);

        if ($fingerprint !== null) {
            try {
                $existing = $this->send('GET', "/account/keys/{$fingerprint}")['ssh_key']['id'] ?? null;
                if (is_int($existing) || is_string($existing)) {
                    return $existing;
                }
            } catch (\Throwable) {
                // Not registered yet; create below.
            }
        }

        try {
            $created = $this->send('POST', '/account/keys', [
                'name' => "upentra-{$name}",
                'public_key' => trim($publicKey),
            ])['ssh_key']['id'] ?? null;

            return is_int($created) || is_string($created) ? $created : $fingerprint;
        } catch (\Throwable) {
            return $fingerprint;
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
        /** @var list<array<string, mixed>> $droplets */
        $droplets = $this->send('GET', '/droplets', ['tag_name' => "{$key}-{$value}", 'per_page' => 1])['droplets'] ?? [];

        return $droplets === [] ? null : $this->toServer($droplets[0]);
    }

    public function listByLabel(string $key, string $value): Collection
    {
        /** @var list<array<string, mixed>> $droplets */
        $droplets = $this->send('GET', '/droplets', ['tag_name' => "{$key}-{$value}", 'per_page' => 200])['droplets'] ?? [];

        return collect($droplets)->map(fn (array $droplet) => $this->toServer($droplet))->values();
    }

    public function getServer(string $providerId): ProviderServer
    {
        return $this->toServer($this->send('GET', "/droplets/{$providerId}")['droplet'] ?? []);
    }

    public function deleteServer(string $providerId): void
    {
        $this->send('DELETE', "/droplets/{$providerId}");
    }

    public function powerOn(string $providerId): void
    {
        $this->action($providerId, ['type' => 'power_on']);
    }

    public function powerOff(string $providerId): void
    {
        $this->action($providerId, ['type' => 'power_off']);
    }

    public function reboot(string $providerId): void
    {
        $this->action($providerId, ['type' => 'reboot']);
    }

    public function resize(string $providerId, string $size): void
    {
        $this->action($providerId, ['type' => 'resize', 'size' => $size, 'disk' => false]);
    }

    public function snapshot(string $providerId, string $name): void
    {
        $this->action($providerId, ['type' => 'snapshot', 'name' => $name]);
    }

    /** Restores the droplet from the newest of its own snapshots with this name. */
    public function restoreSnapshot(string $providerId, string $name): bool
    {
        /** @var list<array{id: int|string, name?: string}> $snapshots */
        $snapshots = $this->send('GET', "/droplets/{$providerId}/snapshots", ['per_page' => 200])['snapshots'] ?? [];

        $snapshot = collect($snapshots)->last(fn (array $s): bool => ($s['name'] ?? null) === $name);

        if ($snapshot === null) {
            return false;
        }

        $this->action($providerId, ['type' => 'restore', 'image' => (int) $snapshot['id']]);

        return true;
    }

    /**
     * The whole DigitalOcean account's billing: month-to-date usage and balance
     * (GET /v2/customers/my/balance). Includes resources Upentra doesn't manage.
     *
     * @return array{monthToDateUsage: string, accountBalance: string, monthToDateBalance: string, generatedAt: string|null}
     */
    public function balance(): array
    {
        $b = $this->send('GET', '/customers/my/balance');

        return [
            'monthToDateUsage' => (string) ($b['month_to_date_usage'] ?? '0'),
            'accountBalance' => (string) ($b['account_balance'] ?? '0'),
            'monthToDateBalance' => (string) ($b['month_to_date_balance'] ?? '0'),
            'generatedAt' => isset($b['generated_at']) ? (string) $b['generated_at'] : null,
        ];
    }

    public function getMetrics(string $providerId): ProviderMetrics
    {
        // Metrics come from the Upentra agent; the provider's monitoring API is not used.
        return new ProviderMetrics;
    }

    public function listRegions(): Collection
    {
        /** @var list<array{slug: string, name: string, available: bool}> $regions */
        $regions = $this->send('GET', '/regions', ['per_page' => 200])['regions'] ?? [];

        return collect($regions)->map(fn (array $r) => new ProviderRegion($r['slug'], $r['name'], (bool) $r['available']))->values();
    }

    public function listSizes(): Collection
    {
        /** @var list<array<string, mixed>> $sizes */
        $sizes = $this->send('GET', '/sizes', ['per_page' => 200])['sizes'] ?? [];

        return collect($sizes)->map(fn (array $s) => new ProviderSize(
            slug: (string) $s['slug'],
            name: sprintf('%d vCPU · %s GB', $s['vcpus'], rtrim(rtrim(number_format(((int) $s['memory']) / 1024, 1), '0'), '.')),
            cpus: (int) $s['vcpus'],
            memoryMb: (int) $s['memory'],
            diskGb: (int) $s['disk'],
            priceHourly: self::decimal($s['price_hourly'], 5),
            priceMonthly: self::decimal($s['price_monthly'], 2),
            currency: 'USD',
            regions: array_values(array_map('strval', (array) $s['regions'])),
            available: (bool) ($s['available'] ?? true),
        ))->values();
    }

    public function uploadSshKey(string $name, string $publicKey): string
    {
        $json = $this->send('POST', '/account/keys', ['name' => $name, 'public_key' => $publicKey]);

        return (string) ($json['ssh_key']['id'] ?? '');
    }

    public function validateCredentials(): bool
    {
        return $this->http()->get('/account')->successful();
    }

    protected function retryAfter(Response $response): int
    {
        $reset = $response->header('ratelimit-reset');

        return is_numeric($reset) ? max(1, (int) $reset - now()->getTimestamp()) : parent::retryAfter($response);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function action(string $providerId, array $body): void
    {
        $this->send('POST', "/droplets/{$providerId}/actions", $body);
    }

    /**
     * @param  array<string, mixed>  $droplet
     */
    private function toServer(array $droplet): ProviderServer
    {
        /** @var array{v4?: list<array{ip_address: string, type: string}>, v6?: list<array{ip_address: string, type: string}>} $networks */
        $networks = $droplet['networks'] ?? [];
        $publicV4 = collect($networks['v4'] ?? [])->firstWhere('type', 'public');
        $publicV6 = collect($networks['v6'] ?? [])->firstWhere('type', 'public');

        return new ProviderServer(
            id: (string) ($droplet['id'] ?? ''),
            status: match ($droplet['status'] ?? null) {
                'new' => ProviderServerStatus::Provisioning,
                'active' => ProviderServerStatus::Active,
                'off' => ProviderServerStatus::Off,
                default => ProviderServerStatus::Unknown,
            },
            ipv4: is_array($publicV4) ? (string) $publicV4['ip_address'] : null,
            ipv6: is_array($publicV6) ? (string) $publicV6['ip_address'] : null,
            name: isset($droplet['name']) ? (string) $droplet['name'] : null,
            createdAt: isset($droplet['created_at']) ? CarbonImmutable::parse((string) $droplet['created_at']) : null,
        );
    }
}
