<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\BillingServiceProvider;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Domains\Exceptions\DnsException;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Domains\Services\CloudflareConnection;
use App\Domains\Domains\Services\OriginCertificate;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\BrandTheme;
use App\Domains\Platform\Services\Favicon;
use App\Domains\Platform\Services\Logo;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlatformSettingsController extends Controller
{
    public function edit(PlatformSettings $settings): Response
    {
        return Inertia::render('admin/settings', [
            'settings' => [
                ...$settings->serverModes(),
                'waf' => (bool) $settings->get(PlatformSettingKey::WafEnabled),
                'email_verification' => (bool) $settings->get(PlatformSettingKey::EmailVerificationEnabled),
            ],
            'managedReadiness' => [
                'providerAccounts' => ProviderAccount::query()->whereNull('team_id')->count(),
                'hasGlobalMarkup' => MarkupRule::query()->where('scope', 'global')->exists(),
                'catalogSizes' => ProviderSize::query()->where('available', true)->count(),
            ],
            'billing' => $this->billingProps($settings),
            'providerOAuth' => $this->providerOAuthProps($settings),
            'github' => $this->gitHubProps($settings),
            'general' => [
                'app_name' => (string) $settings->get(PlatformSettingKey::AppName),
                'favicon_url' => app(Favicon::class)->url(),
                'logo_url' => app(Logo::class)->url(),
                'theme' => BrandTheme::resolve($settings->get(PlatformSettingKey::BrandTheme)),
                'default_theme' => BrandTheme::teal(),
                'theme_presets' => BrandTheme::presetOptions(),
            ],
            'cloudflare' => $this->cloudflareProps(),
            'buildBoost' => BuildBoostSettingsController::props($settings),
            'wordfence' => WordfenceSettingsController::props($settings),
            'ai' => AiSettingsController::props($settings),
        ]);
    }

    /**
     * Free app addresses under the platform's Cloudflare zone. An empty base domain turns it
     * off: new apps go back to sslip.io. The token is checked (and the zone found) before
     * anything is saved, and it is stored encrypted and never sent back to the browser.
     */
    public function updateCloudflare(Request $request, PlatformSettings $settings, CloudflareConfig $cloudflare, CloudflareConnection $connection): RedirectResponse
    {
        $validated = $this->validateCloudflare($request);

        /** @var User $user */
        $user = $request->user();

        if ($validated['base_domain'] === null) {
            foreach ([PlatformSettingKey::CloudflareBaseDomain, PlatformSettingKey::CloudflareApiToken, PlatformSettingKey::CloudflareZoneId] as $key) {
                $settings->set($key, '', $user); // the column is NOT NULL
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => 'Cloudflare turned off. New apps get a sslip.io address.']);

            return back();
        }

        $token = $validated['api_token'] ?? ($cloudflare->fromSettings() ? $cloudflare->token() : '');

        if ($token === '') {
            throw ValidationException::withMessages(['api_token' => 'Enter a Cloudflare API token.']);
        }

        $zone = $this->checkCloudflare($connection, $token, $validated);

        $settings->set(PlatformSettingKey::CloudflareBaseDomain, $validated['base_domain'], $user);
        $settings->set(PlatformSettingKey::CloudflareZoneId, $zone['zone_id'], $user);
        $settings->set(PlatformSettingKey::CloudflareProxied, $validated['proxied'], $user);

        if ($validated['api_token'] !== null) {
            $settings->set(PlatformSettingKey::CloudflareApiToken, Crypt::encryptString($validated['api_token']), $user);
        }

        $message = "Cloudflare saved. New apps get a free address under {$validated['base_domain']}.";
        Inertia::flash('toast', ['type' => $zone['warnings'] === [] ? 'success' : 'warning', 'message' => implode(' ', [$message, ...$zone['warnings']])]);

        return back();
    }

    /** Checks the entered (or saved) token and zone without saving anything. */
    public function testCloudflare(Request $request, CloudflareConfig $cloudflare, CloudflareConnection $connection): RedirectResponse
    {
        $validated = $this->validateCloudflare($request);
        $token = $validated['api_token'] ?? ($cloudflare->fromSettings() ? $cloudflare->token() : '');

        if ($validated['base_domain'] === null || $token === '') {
            throw ValidationException::withMessages(['base_domain' => 'Enter a base domain and API token to test.']);
        }

        $zone = $this->checkCloudflare($connection, $token, $validated);
        $message = "Connected to the Cloudflare zone {$zone['zone_name']} ({$zone['zone_id']}).";

        Inertia::flash('toast', ['type' => $zone['warnings'] === [] ? 'success' : 'warning', 'message' => implode(' ', [$message, ...$zone['warnings']])]);

        return back();
    }

    /** Has Cloudflare sign an origin certificate for *.base domain; proxied addresses need it. */
    public function issueCloudflareOrigin(CloudflareConfig $cloudflare, OriginCertificate $origin): RedirectResponse
    {
        if (! $cloudflare->configured()) {
            throw ValidationException::withMessages(['origin' => 'Save the Cloudflare settings first.']);
        }

        try {
            $origin->issue();
        } catch (DnsException $e) {
            throw ValidationException::withMessages(['origin' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Got an origin certificate for *.{$cloudflare->baseDomain()}. New apps are now proxied through Cloudflare."]);

        return back();
    }

    /** @return array{base_domain: string|null, api_token: string|null, zone_id: string|null, proxied: bool} */
    private function validateCloudflare(Request $request): array
    {
        $validated = $request->validate([
            'base_domain' => ['nullable', 'string', 'max:200', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\.?$/i'],
            'api_token' => ['nullable', 'string', 'max:255'],
            'zone_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{32}$/i'],
            'proxied' => ['required', 'boolean'],
        ], [
            'base_domain.regex' => 'Enter a domain like apps.example.com.',
            'zone_id.regex' => 'A zone ID is 32 letters and digits (Cloudflare → your domain → Overview).',
        ]);

        $domain = $this->nullIfEmpty($validated['base_domain'] ?? null);
        $zone = $this->nullIfEmpty($validated['zone_id'] ?? null);

        return [
            'base_domain' => $domain === null ? null : strtolower(rtrim($domain, '.')),
            'api_token' => $this->nullIfEmpty($validated['api_token'] ?? null),
            'zone_id' => $zone === null ? null : strtolower($zone),
            'proxied' => (bool) $validated['proxied'],
        ];
    }

    /**
     * @param  array{base_domain: string|null, api_token: string|null, zone_id: string|null, proxied: bool}  $validated
     * @return array{zone_id: string, zone_name: string, warnings: list<string>}
     */
    private function checkCloudflare(CloudflareConnection $connection, string $token, array $validated): array
    {
        try {
            return $connection->check($token, (string) $validated['base_domain'], $validated['zone_id'], $validated['proxied']);
        } catch (DnsException $e) {
            throw ValidationException::withMessages([$validated['zone_id'] !== null ? 'zone_id' : 'api_token' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function cloudflareProps(): array
    {
        $cloudflare = app(CloudflareConfig::class);
        $fromSettings = $cloudflare->fromSettings();
        $fromEnv = ! $fromSettings && $cloudflare->configured();

        return [
            'base_domain' => $fromSettings ? $cloudflare->baseDomain() : '',
            'zone_id' => $fromSettings ? $cloudflare->zoneId() : '',
            'proxied' => $cloudflare->proxied(),
            'has_api_token' => $fromSettings && $cloudflare->token() !== '',
            'configured' => $cloudflare->configured(),
            // Set through CLOUDFLARE_API_TOKEN / PLATFORM_DOMAIN in .env instead of here.
            'env_domain' => $fromEnv ? $cloudflare->baseDomain() : null,
            'has_origin_certificate' => $cloudflare->configured() && app(OriginCertificate::class)->current() !== null,
        ];
    }

    /** App name chosen in the setup wizard; overrides APP_NAME from the next request. */
    public function updateGeneral(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate(['app_name' => ['required', 'string', 'max:60']]);

        /** @var User $user */
        $user = $request->user();
        $settings->set(PlatformSettingKey::AppName, trim((string) $validated['app_name']), $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'App name saved.']);

        return back();
    }

    /** Browser-tab icon for every page. PNG, SVG or ICO, up to 512 KB. */
    public function updateFavicon(Request $request, Favicon $favicon): RedirectResponse
    {
        $request->validate([
            'favicon' => ['required', 'file', 'max:512', 'mimes:png,svg,ico', 'extensions:png,svg,ico'],
        ], [
            'favicon.mimes' => 'Upload a PNG, SVG or ICO file.',
            'favicon.extensions' => 'Upload a PNG, SVG or ICO file.',
            'favicon.max' => 'The favicon must be 512 KB or smaller.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('favicon');

        if (strtolower($file->getClientOriginalExtension()) === 'svg' && ! Favicon::svgIsSafe((string) $file->get())) {
            throw ValidationException::withMessages(['favicon' => 'This SVG is not a plain image (it has scripts, links or HTML). Upload a plain SVG, a PNG or an ICO.']);
        }

        /** @var User $user */
        $user = $request->user();
        $favicon->store($file, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Favicon saved.']);

        return back();
    }

    public function destroyFavicon(Request $request, Favicon $favicon): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $favicon->reset($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Favicon reset to the Upentra default.']);

        return back();
    }

    /** Logo in the sidebar and on the sign-in pages. PNG, SVG, JPG or WebP, up to 1 MB. */
    public function updateLogo(Request $request, Logo $logo): RedirectResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'max:1024', 'mimes:png,svg,jpg,jpeg,webp', 'extensions:png,svg,jpg,jpeg,webp'],
        ], [
            'logo.mimes' => 'Upload a PNG, SVG, JPG or WebP file.',
            'logo.extensions' => 'Upload a PNG, SVG, JPG or WebP file.',
            'logo.max' => 'The logo must be 1 MB or smaller.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('logo');

        if (strtolower($file->getClientOriginalExtension()) === 'svg' && ! Favicon::svgIsSafe((string) $file->get())) {
            throw ValidationException::withMessages(['logo' => 'This SVG is not a plain image (it has scripts, links or HTML). Upload a plain SVG, a PNG, JPG or WebP.']);
        }

        /** @var User $user */
        $user = $request->user();
        $logo->store($file, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Logo saved.']);

        return back();
    }

    public function destroyLogo(Request $request, Logo $logo): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $logo->reset($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Logo reset to the Upentra mark.']);

        return back();
    }

    public function updateBilling(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'require_payment_for_managed' => ['required', 'boolean'],
            'stripe_key' => ['nullable', 'string', 'max:255'],
            'stripe_secret' => ['nullable', 'string', 'max:255'],
            'clear_stripe_secret' => ['sometimes', 'boolean'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255'],
            'clear_stripe_webhook_secret' => ['sometimes', 'boolean'],
            'stripe_metered_price_id' => ['nullable', 'string', 'max:255'],
            'stripe_meter_event' => ['nullable', 'string', 'max:255'],
            'billing_threshold_cents' => ['required', 'integer', 'min:100', 'max:10000000'],
            'billing_grace_days' => ['required', 'integer', 'min:1', 'max:90'],
            'billing_delete_after_days' => ['required', 'integer', 'min:1', 'max:180'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $settings->set(PlatformSettingKey::BillingRequirePaymentForManaged, (bool) $validated['require_payment_for_managed'], $user);
        $settings->set(PlatformSettingKey::StripeKey, $this->nullIfEmpty($validated['stripe_key'] ?? null), $user);
        $settings->set(PlatformSettingKey::StripeMeteredPriceId, $this->nullIfEmpty($validated['stripe_metered_price_id'] ?? null), $user);
        $settings->set(PlatformSettingKey::StripeMeterEvent, $this->nullIfEmpty($validated['stripe_meter_event'] ?? null), $user);
        $settings->set(PlatformSettingKey::BillingThresholdCents, (int) $validated['billing_threshold_cents'], $user);
        $settings->set(PlatformSettingKey::BillingGraceDays, (int) $validated['billing_grace_days'], $user);
        $settings->set(PlatformSettingKey::BillingDeleteAfterDays, (int) $validated['billing_delete_after_days'], $user);

        if ((bool) ($validated['clear_stripe_secret'] ?? false)) {
            $settings->set(PlatformSettingKey::StripeSecret, null, $user);
        } elseif ($this->nullIfEmpty($validated['stripe_secret'] ?? null) !== null) {
            $settings->set(PlatformSettingKey::StripeSecret, Crypt::encryptString(trim((string) $validated['stripe_secret'])), $user);
        }

        if ((bool) ($validated['clear_stripe_webhook_secret'] ?? false)) {
            $settings->set(PlatformSettingKey::StripeWebhookSecret, null, $user);
        } elseif ($this->nullIfEmpty($validated['stripe_webhook_secret'] ?? null) !== null) {
            $settings->set(PlatformSettingKey::StripeWebhookSecret, Crypt::encryptString(trim((string) $validated['stripe_webhook_secret'])), $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment & billing configuration saved.']);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function billingProps(PlatformSettings $settings): array
    {
        $secret = BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::StripeSecret))
            ?? (is_string(config('cashier.secret')) ? config('cashier.secret') : null);
        $webhookSecret = BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::StripeWebhookSecret))
            ?? (is_string(config('cashier.webhook.secret')) ? config('cashier.webhook.secret') : null);

        return [
            'require_payment_for_managed' => (bool) $settings->get(PlatformSettingKey::BillingRequirePaymentForManaged),
            'stripe_key' => (string) ($settings->get(PlatformSettingKey::StripeKey) ?? config('cashier.key', '')),
            'has_stripe_secret' => is_string($secret) && trim($secret) !== '',
            'stripe_secret_preview' => is_string($secret) && strlen($secret) > 8 ? substr($secret, 0, 7).'••••'.substr($secret, -4) : '',
            'has_webhook_secret' => is_string($webhookSecret) && trim($webhookSecret) !== '',
            'webhook_secret_preview' => is_string($webhookSecret) && strlen($webhookSecret) > 8 ? substr($webhookSecret, 0, 7).'••••'.substr($webhookSecret, -4) : '',
            'stripe_metered_price_id' => (string) ($settings->get(PlatformSettingKey::StripeMeteredPriceId) ?? config('billing.metered_price_id', '')),
            'stripe_meter_event' => (string) ($settings->get(PlatformSettingKey::StripeMeterEvent) ?? config('billing.meter_event', 'upentra_managed_usage')),
            'billing_threshold_cents' => (int) $settings->get(PlatformSettingKey::BillingThresholdCents),
            'billing_grace_days' => (int) $settings->get(PlatformSettingKey::BillingGraceDays),
            'billing_delete_after_days' => (int) $settings->get(PlatformSettingKey::BillingDeleteAfterDays),
            'webhook_url' => url('/stripe/webhook'),
        ];
    }

    /** DigitalOcean OAuth app used by "Authorize on DigitalOcean". The secret is stored encrypted. */
    public function updateProviderOAuth(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'digitalocean_client_id' => ['nullable', 'string', 'max:255'],
            'digitalocean_client_secret' => ['nullable', 'string', 'max:255'],
            'clear_digitalocean_client_secret' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $settings->set(PlatformSettingKey::DigitalOceanOAuthClientId, $this->nullIfEmpty($validated['digitalocean_client_id'] ?? null), $user);

        if ((bool) ($validated['clear_digitalocean_client_secret'] ?? false)) {
            $settings->set(PlatformSettingKey::DigitalOceanOAuthClientSecret, null, $user);
        } elseif ($this->nullIfEmpty($validated['digitalocean_client_secret'] ?? null) !== null) {
            $settings->set(PlatformSettingKey::DigitalOceanOAuthClientSecret, Crypt::encryptString(trim((string) $validated['digitalocean_client_secret'])), $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Provider authorization settings saved.']);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function providerOAuthProps(PlatformSettings $settings): array
    {
        $secret = BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::DigitalOceanOAuthClientSecret));

        return [
            'digitalocean_client_id' => (string) ($settings->get(PlatformSettingKey::DigitalOceanOAuthClientId) ?? ''),
            'has_digitalocean_client_secret' => is_string($secret) && trim($secret) !== '',
            'digitalocean_client_secret_preview' => is_string($secret) && strlen($secret) > 8 ? substr($secret, 0, 4).'••••'.substr($secret, -4) : '',
            'digitalocean_configured' => app(DigitalOceanOAuth::class)->isConfigured(),
            'digitalocean_callback_url' => DigitalOceanOAuth::redirectUri(),
        ];
    }

    /**
     * GitHub OAuth app for "Connect GitHub" (repositories) and "Continue with GitHub" (sign in).
     * Saved values override GITHUB_CLIENT_ID / GITHUB_CLIENT_SECRET; the secret is encrypted.
     */
    public function updateGitHub(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'clear_client_secret' => ['sometimes', 'boolean'],
            'sign_in_enabled' => ['required', 'boolean'],
            'repositories_enabled' => ['required', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Empty strings, not null: the value column is NOT NULL. Empty means "use .env".
        $settings->set(PlatformSettingKey::GitHubOAuthClientId, $this->nullIfEmpty($validated['client_id'] ?? null) ?? '', $user);
        $settings->set(PlatformSettingKey::GitHubSignInEnabled, (bool) $validated['sign_in_enabled'], $user);
        $settings->set(PlatformSettingKey::GitHubRepositoriesEnabled, (bool) $validated['repositories_enabled'], $user);

        if ((bool) ($validated['clear_client_secret'] ?? false)) {
            $settings->set(PlatformSettingKey::GitHubOAuthClientSecret, '', $user);
        } elseif ($this->nullIfEmpty($validated['client_secret'] ?? null) !== null) {
            $settings->set(PlatformSettingKey::GitHubOAuthClientSecret, Crypt::encryptString(trim((string) $validated['client_secret'])), $user);
        }

        $github = app(GitHubOAuth::class);
        $enabled = (bool) $validated['sign_in_enabled'] || (bool) $validated['repositories_enabled'];
        Inertia::flash('toast', $enabled && ! $github->isConfigured()
            ? ['type' => 'warning', 'message' => 'GitHub settings saved, but GitHub stays off until both the client ID and secret are set.']
            : ['type' => 'success', 'message' => 'GitHub settings saved.']);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function gitHubProps(PlatformSettings $settings): array
    {
        $github = app(GitHubOAuth::class);
        $savedSecret = BillingServiceProvider::decryptSetting($settings->get(PlatformSettingKey::GitHubOAuthClientSecret));
        $secret = $github->clientSecret();

        return [
            'client_id' => (string) ($settings->get(PlatformSettingKey::GitHubOAuthClientId) ?? ''),
            'has_client_secret' => is_string($savedSecret) && trim($savedSecret) !== '',
            'client_secret_preview' => is_string($secret) && strlen($secret) > 8 ? substr($secret, 0, 4).'••••'.substr($secret, -4) : '',
            // Set through GITHUB_CLIENT_ID / GITHUB_CLIENT_SECRET in .env instead of here.
            'env_client_id' => ! $github->fromSettings() && $github->isConfigured() ? $github->clientId() : null,
            'configured' => $github->isConfigured(),
            'sign_in_enabled' => (bool) $settings->get(PlatformSettingKey::GitHubSignInEnabled),
            'repositories_enabled' => (bool) $settings->get(PlatformSettingKey::GitHubRepositoriesEnabled),
            'callback_url' => GitHubOAuth::callbackUrl(),
            'homepage_url' => url('/'),
        ];
    }

    private function nullIfEmpty(?string $value): ?string
    {
        $trimmed = $value !== null ? trim($value) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'managed' => ['required', 'boolean'],
            'own_provider' => ['required', 'boolean'],
            'byo' => ['required', 'boolean'],
            'waf' => ['sometimes', 'boolean'],
            'email_verification' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $settings->set(PlatformSettingKey::ManagedServersEnabled, (bool) $validated['managed'], $user);
        $settings->set(PlatformSettingKey::OwnProviderServersEnabled, (bool) $validated['own_provider'], $user);
        $settings->set(PlatformSettingKey::ByoServersEnabled, (bool) $validated['byo'], $user);

        if (array_key_exists('waf', $validated)) {
            $settings->set(PlatformSettingKey::WafEnabled, (bool) $validated['waf'], $user);
        }

        if (array_key_exists('email_verification', $validated)) {
            $settings->set(PlatformSettingKey::EmailVerificationEnabled, (bool) $validated['email_verification'], $user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Platform settings saved.']);

        return back();
    }
}
