<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Domains\Exceptions\DnsException;
use App\Domains\Platform\Models\PlatformSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The Cloudflare Origin CA certificate for the platform domain (*.domain and domain).
 *
 * Free app addresses are proxied by Cloudflare, whose edge certificate is what browsers
 * see. Servers present this origin certificate to Cloudflare only: browsers don't trust
 * it, so a customer with root on their server who copies the key can't impersonate
 * anyone. The zone is set to "Full (strict)" so Cloudflare checks it.
 *
 * Stored in platform settings with the private key encrypted.
 */
final class OriginCertificate
{
    public const SETTING = 'cloudflare_origin_certificate';

    /** Cloudflare's longest validity, in days (15 years). */
    private const VALIDITY_DAYS = 5475;

    public function __construct(private readonly CloudflareConfig $cloudflare) {}

    /** Whether free addresses should be proxied: the proxy is on and a certificate exists. */
    public function enabled(): bool
    {
        return $this->cloudflare->proxied() && $this->current() !== null;
    }

    /**
     * The certificate for the current base domain. One issued for another base domain
     * (the super admin changed it) doesn't count; certificates stored before the domain
     * was recorded are assumed to match.
     *
     * @return array{certificate: string, key: string}|null
     */
    public function current(): ?array
    {
        $value = PlatformSetting::query()->find(self::SETTING)?->value;

        if (! is_array($value) || ! is_string($value['certificate'] ?? null) || ! is_string($value['key'] ?? null)) {
            return null;
        }

        if (is_string($value['domain'] ?? null) && $value['domain'] !== $this->cloudflare->baseDomain()) {
            return null;
        }

        return ['certificate' => $value['certificate'], 'key' => decrypt($value['key'], false)];
    }

    public function store(string $certificate, string $key): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => self::SETTING], ['value' => [
            'certificate' => $certificate,
            'key' => encrypt($key, false),
            'domain' => $this->cloudflare->baseDomain(),
        ]]);
    }

    /**
     * Creates a key and CSR here, has Cloudflare sign it, stores both, and sets the zone's
     * SSL mode to Full (strict).
     *
     * @return array{certificate: string, key: string}
     *
     * @throws DnsException
     */
    public function issue(): array
    {
        $domain = $this->cloudflare->baseDomain();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $key === false ? false : openssl_csr_new(['commonName' => $domain, 'organizationName' => 'Upentra'], $key, ['digest_alg' => 'sha256']);

        if ($key === false || ! $csr instanceof \OpenSSLCertificateSigningRequest || ! openssl_pkey_export($key, $keyPem) || ! openssl_csr_export($csr, $csrPem)) {
            throw new RuntimeException('Could not create a key and certificate request.');
        }

        $certificate = $this->call('post', '/certificates', [
            'hostnames' => ["*.{$domain}", $domain],
            'requested_validity' => self::VALIDITY_DAYS,
            'request_type' => 'origin-rsa',
            'csr' => $csrPem,
        ])['result']['certificate'] ?? null;

        if (! is_string($certificate) || ! str_contains($certificate, 'BEGIN CERTIFICATE')) {
            throw new DnsException('Cloudflare did not return an origin certificate.');
        }

        $this->call('patch', '/zones/'.$this->cloudflare->zoneId().'/settings/ssl', ['value' => 'strict']);
        $this->store($certificate, $keyPem);

        return ['certificate' => $certificate, 'key' => $keyPem];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws DnsException
     */
    private function call(string $method, string $path, array $body): array
    {
        try {
            $response = Http::baseUrl('https://api.cloudflare.com/client/v4')
                ->withToken($this->cloudflare->token())
                ->acceptJson()->timeout(30)->connectTimeout(5)
                ->{$method}($path, $body);
        } catch (ConnectionException) {
            throw new DnsException("Couldn't reach Cloudflare. Try again in a minute.");
        }

        if (! $response->successful() || $response->json('success') !== true) {
            throw new DnsException('Cloudflare refused the request: '.json_encode($response->json('errors')));
        }

        /** @var array<string, mixed> */
        return (array) $response->json();
    }
}
