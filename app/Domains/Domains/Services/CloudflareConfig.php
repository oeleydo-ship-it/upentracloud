<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Where free app addresses live. A super admin sets a base domain, API token and zone
 * under Platform settings → Cloudflare; new apps then get {slug}-{6 chars}.{base domain}
 * with an A record in that zone. Without it the env config (CLOUDFLARE_API_TOKEN,
 * PLATFORM_DOMAIN) still applies, and with neither new apps get a sslip.io address.
 *
 * Read on every use (settings are cached across processes), so a change reaches queue
 * workers without a restart.
 */
final class CloudflareConfig
{
    public function __construct(private readonly PlatformSettings $settings) {}

    /** Super Admin has saved a Cloudflare base domain (it then wins over the env config). */
    public function fromSettings(): bool
    {
        return $this->stored(PlatformSettingKey::CloudflareBaseDomain) !== null;
    }

    /** Free addresses go through Cloudflare DNS instead of sslip.io. */
    public function configured(): bool
    {
        if ($this->fromSettings()) {
            return $this->token() !== '' && $this->zoneId() !== '';
        }

        return config('domains.dns_driver') === 'cloudflare';
    }

    public function baseDomain(): string
    {
        return $this->stored(PlatformSettingKey::CloudflareBaseDomain) ?? (string) config('domains.platform_domain');
    }

    public function token(): string
    {
        if ($this->fromSettings()) {
            $stored = $this->stored(PlatformSettingKey::CloudflareApiToken);

            try {
                return $stored === null ? '' : Crypt::decryptString($stored);
            } catch (Throwable) {
                return ''; // APP_KEY changed: the token has to be entered again.
            }
        }

        return (string) config('domains.cloudflare.token');
    }

    public function zoneId(): string
    {
        return $this->fromSettings()
            ? ($this->stored(PlatformSettingKey::CloudflareZoneId) ?? '')
            : (string) config('domains.cloudflare.zone_id');
    }

    /** Proxy free addresses through Cloudflare (used once an origin certificate exists). */
    public function proxied(): bool
    {
        return $this->fromSettings()
            ? (bool) $this->settings->get(PlatformSettingKey::CloudflareProxied)
            : config('domains.cloudflare.proxy') === true;
    }

    /** Whether a free address is a sslip.io one, which has no DNS record to manage. */
    public static function isSslip(string $hostname): bool
    {
        return str_ends_with($hostname, '.sslip.io');
    }

    private function stored(PlatformSettingKey $key): ?string
    {
        $value = $this->settings->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
