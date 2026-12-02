<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Services;

use App\Domains\Billing\BillingServiceProvider;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;

/**
 * The GitHub OAuth app behind "Connect GitHub" (repositories) and "Continue with GitHub"
 * (sign in / sign up). The client ID and secret come from Super Admin settings (secret
 * encrypted), then GITHUB_CLIENT_ID / GITHUB_CLIENT_SECRET in .env.
 *
 * Both flows return to the one callback URL, so the GitHub OAuth app needs only that.
 */
final class GitHubOAuth
{
    public const REPOSITORY_SCOPES = ['repo', 'admin:repo_hook'];

    public const SIGN_IN_SCOPES = ['read:user', 'user:email'];

    public function __construct(private readonly PlatformSettings $settings) {}

    public function clientId(): ?string
    {
        // An empty saved value means "not set here", so .env applies.
        return self::filled($this->settings->get(PlatformSettingKey::GitHubOAuthClientId))
            ?? self::filled(config('services.github.client_id'));
    }

    public function clientSecret(): ?string
    {
        return self::filled(BillingServiceProvider::decryptSetting($this->settings->get(PlatformSettingKey::GitHubOAuthClientSecret)))
            ?? self::filled(config('services.github.client_secret'));
    }

    /** True when the ID or secret were saved in Platform settings rather than .env. */
    public function fromSettings(): bool
    {
        return self::filled($this->settings->get(PlatformSettingKey::GitHubOAuthClientId)) !== null
            || self::filled($this->settings->get(PlatformSettingKey::GitHubOAuthClientSecret)) !== null;
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== null && $this->clientSecret() !== null;
    }

    public function signInEnabled(): bool
    {
        return $this->isConfigured() && (bool) $this->settings->get(PlatformSettingKey::GitHubSignInEnabled);
    }

    public function repositoriesEnabled(): bool
    {
        return $this->isConfigured() && (bool) $this->settings->get(PlatformSettingKey::GitHubRepositoriesEnabled);
    }

    public static function callbackUrl(): string
    {
        return route('github.callback');
    }

    /**
     * Socialite's GitHub driver, using the saved credentials and the one callback URL.
     * (No return type, so tests can swap the driver with Socialite::shouldReceive().)
     *
     * @return AbstractProvider
     */
    public function driver()
    {
        config([
            'services.github.client_id' => $this->clientId(),
            'services.github.client_secret' => $this->clientSecret(),
            'services.github.redirect' => self::callbackUrl(),
        ]);

        // Socialite's GithubProvider; the contract type doesn't expose setScopes().
        /** @var AbstractProvider $driver */
        $driver = Socialite::driver('github');

        return $driver;
    }

    private static function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
