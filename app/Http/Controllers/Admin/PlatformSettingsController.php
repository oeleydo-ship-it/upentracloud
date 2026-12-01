<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Billing\BillingServiceProvider;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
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
            'general' => ['app_name' => (string) $settings->get(PlatformSettingKey::AppName)],
        ]);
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
