<?php

declare(strict_types=1);

namespace App\Domains\Platform\Enums;

enum PlatformSettingKey: string
{
    case ManagedServersEnabled = 'servers.managed.enabled';
    case OwnProviderServersEnabled = 'servers.own_provider.enabled';
    case ByoServersEnabled = 'servers.byo.enabled';
    case DefaultManagedProvider = 'servers.managed.default_provider';
    case DefaultManagedRegion = 'servers.managed.default_region';
    case BillingGraceDays = 'billing.grace_days';
    case BillingDeleteAfterDays = 'billing.delete_after_days';
    case BillingThresholdCents = 'billing.threshold_cents';
    case BillingRequirePaymentForManaged = 'billing.require_payment_for_managed';
    /** Whether a plan's free trial collects a card first, for plans that don't say. */
    case BillingTrialRequiresCard = 'billing.trial_requires_card';
    case StripeKey = 'billing.stripe.key';
    case StripeSecret = 'billing.stripe.secret';
    case StripeWebhookSecret = 'billing.stripe.webhook_secret';
    case StripeMeteredPriceId = 'billing.stripe.metered_price_id';
    case StripeMeterEvent = 'billing.stripe.meter_event';
    case WafEnabled = 'security.waf.enabled';
    case EmailVerificationEnabled = 'auth.email_verification.enabled';
    case DigitalOceanOAuthClientId = 'providers.digitalocean.oauth_client_id';
    case DigitalOceanOAuthClientSecret = 'providers.digitalocean.oauth_client_secret';
    case GitHubOAuthClientId = 'auth.github.client_id';
    case GitHubOAuthClientSecret = 'auth.github.client_secret';
    case GitHubSignInEnabled = 'auth.github.sign_in_enabled';
    case GitHubRepositoriesEnabled = 'auth.github.repositories_enabled';
    case CloudflareBaseDomain = 'domains.cloudflare.base_domain';
    case CloudflareApiToken = 'domains.cloudflare.api_token';
    case CloudflareZoneId = 'domains.cloudflare.zone_id';
    case CloudflareProxied = 'domains.cloudflare.proxied';
    case AppName = 'app.name';
    case Favicon = 'branding.favicon';
    case Logo = 'branding.logo';
    /** The panel's default brand colours: see BrandTheme. Null means Teal. */
    case BrandTheme = 'branding.theme';
    case InstallCompletedAt = 'install.completed_at';
    case BuildBoostEnabled = 'build_boost.enabled';
    case BuildBoostProvider = 'build_boost.provider';
    case BuildBoostPrice8gb = 'build_boost.price_8gb';
    case BuildBoostPrice16gb = 'build_boost.price_16gb';
    case BuildBoostTeamLimit = 'build_boost.team_limit';
    case BuildBoostPlatformLimit = 'build_boost.platform_limit';
    case BuildBoostBucketEndpoint = 'build_boost.bucket.endpoint';
    case BuildBoostBucketRegion = 'build_boost.bucket.region';
    case BuildBoostBucketName = 'build_boost.bucket.name';
    /** Stored with Crypt::encryptString, like StripeSecret. */
    case BuildBoostBucketKey = 'build_boost.bucket.key';
    /** Stored with Crypt::encryptString, like StripeSecret. */
    case BuildBoostBucketSecret = 'build_boost.bucket.secret';
    /** Wordfence Intelligence feed key. Stored with Crypt::encryptString, like StripeSecret. */
    case WordfenceApiKey = 'wordpress_security.wordfence.api_key';
    case WordfenceSyncedAt = 'wordpress_security.wordfence.synced_at';
    case WordfenceSyncCount = 'wordpress_security.wordfence.sync_count';
    case WordfenceSyncError = 'wordpress_security.wordfence.sync_error';

    /** AI Deployment Assistant configuration (managed in Superadmin settings). */
    case AiEnabled = 'ai.enabled';
    case AiProvider = 'ai.provider';
    /** Stored with Crypt::encryptString, like StripeSecret. */
    case AiApiKey = 'ai.api_key';
    case AiModel = 'ai.model';
    case AiBaseUrl = 'ai.base_url';

    public function default(): mixed
    {
        return match ($this) {
            self::ManagedServersEnabled,
            self::OwnProviderServersEnabled,
            self::ByoServersEnabled,
            self::BillingRequirePaymentForManaged,
            self::BillingTrialRequiresCard,
            self::WafEnabled,
            self::CloudflareProxied,
            self::GitHubRepositoriesEnabled => true,
            self::GitHubSignInEnabled,
            self::BuildBoostEnabled,
            self::AiEnabled => false,
            self::AiProvider => 'openai',
            self::AiModel => 'gpt-4o-mini',
            self::AiApiKey,
            self::AiBaseUrl => null,
            self::BuildBoostProvider => 'digitalocean',
            self::BuildBoostPrice8gb => '0.01',
            self::BuildBoostPrice16gb => '0.02',
            self::BuildBoostTeamLimit => 2,
            self::BuildBoostPlatformLimit => 10,
            self::BuildBoostBucketEndpoint,
            self::BuildBoostBucketRegion,
            self::BuildBoostBucketName,
            self::BuildBoostBucketKey,
            self::BuildBoostBucketSecret,
            self::WordfenceApiKey,
            self::WordfenceSyncedAt,
            self::WordfenceSyncCount,
            self::WordfenceSyncError => null,
            self::EmailVerificationEnabled => ! app()->isLocal(),
            self::DefaultManagedProvider,
            self::DefaultManagedRegion,
            self::StripeKey,
            self::StripeSecret,
            self::StripeWebhookSecret,
            self::StripeMeteredPriceId,
            self::StripeMeterEvent,
            self::DigitalOceanOAuthClientId,
            self::DigitalOceanOAuthClientSecret,
            self::GitHubOAuthClientId,
            self::GitHubOAuthClientSecret,
            self::CloudflareBaseDomain,
            self::CloudflareApiToken,
            self::CloudflareZoneId,
            self::Favicon,
            self::Logo,
            self::BrandTheme,
            self::InstallCompletedAt => null,
            self::AppName => (string) config('app.name'),
            self::BillingGraceDays => (int) config('billing.grace_days'),
            self::BillingDeleteAfterDays => (int) config('billing.delete_after_days'),
            self::BillingThresholdCents => (int) config('billing.threshold_cents'),
        };
    }
}
