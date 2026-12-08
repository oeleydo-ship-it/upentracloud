<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\Plan;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;

/*
 * Build boost test helpers, loaded by tests/Pest.php so every test file can use them.
 */

/** Turns Build boost on for the platform: switch, Fake provider account, bucket. */
function enableBuildBoost(): void
{
    $settings = app(PlatformSettings::class);
    $admin = User::factory()->create();
    $settings->set(PlatformSettingKey::BuildBoostEnabled, true, $admin);
    $settings->set(PlatformSettingKey::BuildBoostProvider, ProviderType::Fake->value, $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketEndpoint, 'https://acct.r2.cloudflarestorage.com', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketRegion, 'auto', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketName, 'upentra-builds', $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketKey, Crypt::encryptString('key-id'), $admin);
    $settings->set(PlatformSettingKey::BuildBoostBucketSecret, Crypt::encryptString('secret-key'), $admin);
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'Platform', 'credentials' => ['token' => 't']]);
}

/** A Node app on an x86 Ubuntu 24.04 server, its team on a plan with boost and free minutes. */
function boostableApp(int $freeMinutes = 0, bool $planHasBoost = true): Application
{
    $app = Application::factory()->type(AppType::Node)->create();
    $app->server->forceFill(['os_version' => '24.04', 'arch' => 'x86_64'])->save();
    Plan::query()->where('slug', 'business')->update(['stripe_price_id' => 'price_business_test', 'build_boost' => $planHasBoost, 'build_boost_free_minutes' => $freeMinutes]);
    onPlan($app->team, 'price_business_test');

    return $app->fresh();
}
