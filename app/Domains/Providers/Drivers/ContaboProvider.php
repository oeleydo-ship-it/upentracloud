<?php

declare(strict_types=1);

namespace App\Domains\Providers\Drivers;

use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Data\ProviderMetrics;
use App\Domains\Providers\Data\ProviderRegion;
use App\Domains\Providers\Data\ProviderServer;
use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Exceptions\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Contabo API v1 (https://api.contabo.com). Differences from DigitalOcean/Hetzner:
 *  - OAuth2 password grant with four credentials; the access token is cached until it expires;
 *  - every request carries a fresh x-request-id UUID;
 *  - SSH keys are "secrets" referenced by id;
 *  - instances are monthly contracts: deleting one cancels it at the end of the paid term;
 *  - no product/price catalog API: sizes are entered by a super admin (see ProviderType::listsSizes()).
 */
final class ContaboProvider extends HttpCloudProvider
{
    public const TOKEN_URL = 'https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token';

    /** Contract length in months for new instances. */
    public const PERIOD_MONTHS = 1;

    public const IMAGE_VERSION = '24.04';

    /** Credential keys stored on the provider account. */
    public const CREDENTIALS = ['client_id', 'client_secret', 'api_user', 'api_password'];

    /** @param  array<string, string>  $credentials */
    public function __construct(private readonly array $credentials)
    {
        parent::__construct('');
    }

    protected function baseUrl(): string
    {
        return 'https://api.contabo.com';
    }

    protected function label(): string
    {
        return 'Contabo';
    }

    protected function tokenRejectedMessage(): string
    {
        return 'Contabo rejected the API credentials. Check the client ID, client secret, API user and API password.';
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withToken($this->accessToken())
            ->withHeaders(['x-request-id' => (string) Str::uuid()])
            ->acceptJson()
            ->asJson()
            ->timeout(30)
            ->connectTimeout(5);
    }

    /** @throws ProviderException */
    private function accessToken(): string
    {
        $key = 'contabo:token:'.hash('sha256', implode("\0", array_map(fn (string $k) => (string) ($this->credentials[$k] ?? ''), self::CREDENTIALS)));

        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->connectTimeout(5)->post(self::TOKEN_URL, [
                'grant_type' => 'password',
                'client_id' => (string) ($this->credentials['client_id'] ?? ''),
                'client_secret' => (string) ($this->credentials['client_secret'] ?? ''),
                'username' => (string) ($this->credentials['api_user'] ?? ''),
                'password' => (string) ($this->credentials['api_password'] ?? ''),
            ]);
        } catch (ConnectionException) {
            throw new ProviderException("Couldn't reach Contabo. Try again in a few minutes.");
        }

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new ProviderException($this->tokenRejectedMessage());
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 300);
        Cache::put($key, $token, max(10, $expiresIn - 30));

        return $token;
    }

    public function createServer(CreateServerData $data): ProviderServer
    {
        $payload = [
            'imageId' => $this->ubuntuImageId(),
            'productId' => $data->size,
            'region' => $data->region,
            'period' => self::PERIOD_MONTHS,
            'displayName' => self::displayName($data),
            'defaultUser' => 'root',
            'userData' => $data->userData,
        ];

        if ($data->publicKey !== null) {
            $secretId = $this->ensureSshKey($data->publicKey);
            if ($secretId !== null) {
                $payload['sshKeys'] = [$secretId];
            }
        }

        $json = $this->send('POST', '/v1/compute/instances', $payload);

        /** @var array<string, mixed> $created */
        $created = $json['data'][0] ?? [];

        return $this->toServer($created);
    }

    /**
     * Contabo has no labels to search by, so the Upentra label value goes in the display
     * name: "web-1-abc123 (01jx…)". findByLabel() matches on that suffix.
     */
    private static function displayName(CreateServerData $data): string
    {
        $label = $data->labels !== [] ? ' ('.array_values($data->labels)[0].')' : '';

        return Str::limit($data->name, 255 - strlen($label), '').$label;
    }

    /** @throws ProviderException when no Ubuntu 24.04 standard image is offered */
    private function ubuntuImageId(): string
    {
        /** @var list<array<string, mixed>> $images */
        $images = $this->send('GET', '/v1/compute/images', ['standardImage' => 'true', 'search' => 'ubuntu', 'size' => 100])['data'] ?? [];

        foreach ($images as $image) {
            $name = strtolower((string) ($image['name'] ?? ''));
            $version = (string) ($image['version'] ?? '');

            if (str_contains($name, 'ubuntu') && (str_starts_with($version, self::IMAGE_VERSION) || str_contains($name, self::IMAGE_VERSION))) {
                return (string) $image['imageId'];
            }
        }

        throw new ProviderException('Contabo does not offer an Ubuntu '.self::IMAGE_VERSION.' image right now.');
    }

    /** The secret holding this key, created once per Contabo account. */
    private function ensureSshKey(string $publicKey): ?int
    {
        $name = 'upentra-'.substr(hash('sha256', trim($publicKey)), 0, 16);

        try {
            /** @var list<array{secretId?: int}> $existing */
            $existing = $this->send('GET', '/v1/secrets', ['type' => 'ssh', 'name' => $name])['data'] ?? [];
            if (isset($existing[0]['secretId'])) {
                return (int) $existing[0]['secretId'];
            }
        } catch (\Throwable) {
            // Create below.
        }

        try {
            return (int) $this->uploadSshKey($name, trim($publicKey)) ?: null;
        } catch (\Throwable) {
            // cloud-init still installs the key.
            return null;
        }
    }

    public function findByLabel(string $key, string $value): ?ProviderServer
    {
        /** @var list<array<string, mixed>> $instances */
        $instances = $this->send('GET', '/v1/compute/instances', ['search' => $value, 'size' => 50])['data'] ?? [];

        foreach ($instances as $instance) {
            // A cancelled instance is on its way out (e.g. replaced by a recreate): never adopt it.
            if (str_ends_with((string) ($instance['displayName'] ?? ''), "({$value})") && empty($instance['cancelDate'])) {
                return $this->toServer($instance);
            }
        }

        return null;
    }

    /** Contabo bills monthly, so it never runs build machines; there is nothing to list. */
    public function listByLabel(string $key, string $value): Collection
    {
        return collect();
    }

    public function getServer(string $providerId): ProviderServer
    {
        /** @var array<string, mixed> $instance */
        $instance = $this->send('GET', "/v1/compute/instances/{$providerId}")['data'][0] ?? [];

        return $this->toServer($instance);
    }

    /**
     * Contabo can't delete an instance: this cancels it, and Contabo removes it when the paid
     * term ends. An instance that is already cancelled counts as done.
     */
    public function deleteServer(string $providerId): void
    {
        $instance = $this->send('GET', "/v1/compute/instances/{$providerId}")['data'][0] ?? [];

        if (! empty($instance['cancelDate'])) {
            return;
        }

        $this->send('POST', "/v1/compute/instances/{$providerId}/cancel");
    }

    public function powerOn(string $providerId): void
    {
        $this->send('POST', "/v1/compute/instances/{$providerId}/actions/start");
    }

    public function powerOff(string $providerId): void
    {
        $this->send('POST', "/v1/compute/instances/{$providerId}/actions/stop");
    }

    public function reboot(string $providerId): void
    {
        $this->send('POST', "/v1/compute/instances/{$providerId}/actions/restart");
    }

    public function resize(string $providerId, string $size): void
    {
        throw new ProviderException("Contabo plans can't be changed through the API. Upgrade the server in Contabo's control panel.");
    }

    public function snapshot(string $providerId, string $name): void
    {
        // Contabo allows 1-30 letters, numbers, spaces and dashes.
        $safe = trim(substr((string) preg_replace('/[^A-Za-z0-9 -]+/', '-', $name), 0, 30)) ?: 'upentra';

        $this->send('POST', "/v1/compute/instances/{$providerId}/snapshots", ['name' => $safe, 'description' => Str::limit($name, 255, '')]);
    }

    public function getMetrics(string $providerId): ProviderMetrics
    {
        return new ProviderMetrics;
    }

    /** One region per Contabo region slug (EU, US-central, SIN…), for data centers that host VPS. */
    public function listRegions(): Collection
    {
        /** @var list<array<string, mixed>> $centers */
        $centers = $this->send('GET', '/v1/data-centers', ['size' => 100])['data'] ?? [];

        return collect($centers)
            ->filter(fn (array $c) => ! isset($c['capabilities']) || in_array('VPS', (array) $c['capabilities'], true))
            ->filter(fn (array $c) => ! empty($c['regionSlug']))
            ->unique('regionSlug')
            ->map(fn (array $c) => new ProviderRegion((string) $c['regionSlug'], (string) ($c['regionName'] ?? $c['regionSlug']), true))
            ->values();
    }

    /** Contabo publishes no product catalog; super admins enter products (ProviderType::listsSizes()). */
    public function listSizes(): Collection
    {
        return collect();
    }

    public function uploadSshKey(string $name, string $publicKey): string
    {
        $json = $this->send('POST', '/v1/secrets', ['name' => $name, 'value' => $publicKey, 'type' => 'ssh']);

        return (string) ($json['data'][0]['secretId'] ?? '');
    }

    public function validateCredentials(): bool
    {
        try {
            $this->send('GET', '/v1/compute/instances', ['size' => 1]);

            return true;
        } catch (ProviderException $e) {
            if ($e->getMessage() === $this->tokenRejectedMessage()) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $instance
     */
    private function toServer(array $instance): ProviderServer
    {
        /** @var array{v4?: array{ip?: string}|null, v6?: array{ip?: string}|null} $ip */
        $ip = $instance['ipConfig'] ?? [];

        return new ProviderServer(
            id: (string) ($instance['instanceId'] ?? ''),
            status: match ($instance['status'] ?? null) {
                'provisioning', 'installing', 'manual_provisioning', 'pending_payment',
                'verification_required', 'reset_password', 'uninstalled' => ProviderServerStatus::Provisioning,
                'running' => ProviderServerStatus::Active,
                'stopped' => ProviderServerStatus::Off,
                default => ProviderServerStatus::Unknown,
            },
            ipv4: ($ip['v4']['ip'] ?? null) ?: null,
            ipv6: ($ip['v6']['ip'] ?? null) ?: null,
        );
    }
}
