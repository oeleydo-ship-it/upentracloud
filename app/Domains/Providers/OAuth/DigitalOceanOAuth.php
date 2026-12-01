<?php

declare(strict_types=1);

namespace App\Domains\Providers\OAuth;

use App\Domains\Billing\BillingServiceProvider;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * "Authorize on DigitalOcean": the OAuth 2 authorization-code flow against DigitalOcean's
 * own login. Access tokens last 30 days; refresh() swaps the refresh token for a new pair.
 * The client ID and secret come from Super Admin settings (secret encrypted), then .env.
 *
 * Stored credentials: token, refresh_token, expires_at (ISO 8601) and oauth = "digitalocean".
 */
final class DigitalOceanOAuth
{
    public const AUTHORIZE_URL = 'https://cloud.digitalocean.com/v1/oauth/authorize';

    public const TOKEN_URL = 'https://cloud.digitalocean.com/v1/oauth/token';

    /** Refresh when the access token has less than this long left. */
    public const REFRESH_WITHIN_DAYS = 7;

    public function __construct(private readonly PlatformSettings $settings) {}

    public function clientId(): ?string
    {
        $value = $this->settings->get(PlatformSettingKey::DigitalOceanOAuthClientId) ?? config('services.digitalocean.client_id');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function clientSecret(): ?string
    {
        $value = BillingServiceProvider::decryptSetting($this->settings->get(PlatformSettingKey::DigitalOceanOAuthClientSecret))
            ?? config('services.digitalocean.client_secret');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== null && $this->clientSecret() !== null;
    }

    public static function redirectUri(): string
    {
        return route('providers.digitalocean.callback');
    }

    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'read write',
            'state' => $state,
        ]);
    }

    /**
     * Trades the authorization code for tokens.
     *
     * @return array{credentials: array<string, string>, accountName: string|null}
     *
     * @throws ProviderException when DigitalOcean refuses the code
     */
    public function exchange(string $code): array
    {
        $body = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri' => self::redirectUri(),
        ]);

        $info = is_array($body['info'] ?? null) ? $body['info'] : [];
        $email = is_string($info['email'] ?? null) ? $info['email'] : null;
        $name = is_string($info['name'] ?? null) && $info['name'] !== '' ? $info['name'] : $email;

        return ['credentials' => self::credentials($body), 'accountName' => $name];
    }

    /**
     * Renews an OAuth account's tokens when they are close to expiring. Accounts created
     * from a pasted token are returned untouched. A lock keeps two workers from spending
     * the same single-use refresh token.
     */
    public function refreshIfNeeded(ProviderAccount $account): ProviderAccount
    {
        if (! self::isOAuth($account) || ! self::expiresSoon($account)) {
            return $account;
        }

        return Cache::lock("provider-oauth-refresh:{$account->id}", 30)->block(20, function () use ($account): ProviderAccount {
            $account->refresh();
            if (! self::expiresSoon($account)) {
                return $account;
            }

            $body = $this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $account->credentials['refresh_token'],
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
            ]);

            $account->forceFill(['credentials' => self::credentials($body), 'last_validated_at' => Date::now()])->save();

            return $account;
        });
    }

    public static function isOAuth(ProviderAccount $account): bool
    {
        return $account->type === ProviderType::DigitalOcean
            && ($account->credentials['oauth'] ?? null) === 'digitalocean'
            && ($account->credentials['refresh_token'] ?? '') !== '';
    }

    private static function expiresSoon(ProviderAccount $account): bool
    {
        $expiresAt = $account->credentials['expires_at'] ?? null;

        try {
            return $expiresAt === null || Date::parse($expiresAt)->lt(Date::now()->addDays(self::REFRESH_WITHIN_DAYS));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    private function tokenRequest(array $query): array
    {
        if (! $this->isConfigured()) {
            throw new ProviderException('DigitalOcean authorization is not set up on this platform.');
        }

        try {
            // DigitalOcean reads these as query parameters on a POST.
            $response = Http::timeout(15)->acceptJson()->post(self::TOKEN_URL.'?'.http_build_query($query));
        } catch (Throwable) {
            throw new ProviderException("Couldn't reach DigitalOcean. Try again.");
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! is_string($body['access_token'] ?? null) || ! is_string($body['refresh_token'] ?? null)) {
            throw new ProviderException('DigitalOcean did not accept the authorization. Try again.');
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, string>
     */
    private static function credentials(array $body): array
    {
        $expiresIn = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : 2592000;

        return [
            'token' => (string) $body['access_token'],
            'refresh_token' => (string) $body['refresh_token'],
            'expires_at' => Date::now()->addSeconds($expiresIn)->toIso8601String(),
            'oauth' => 'digitalocean',
        ];
    }
}
