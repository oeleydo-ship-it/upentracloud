<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;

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

beforeEach(function () {
    $this->billing = FakeBillingGateway::install();
});

it('allows an eligible app', function () {
    enableBuildBoost();

    expect(app(BoostEligibility::class)->reason(boostableApp(), BoostSize::Gb8))->toBeNull();
});

it('is unavailable while the platform switch is off', function () {
    enableBuildBoost();
    app(PlatformSettings::class)->set(PlatformSettingKey::BuildBoostEnabled, false, User::factory()->create());

    expect(app(BoostEligibility::class)->reason(boostableApp(), BoostSize::Gb8))->toBe("Build boost isn't available right now.");
});

it('is unavailable without a bucket or a platform provider account', function () {
    enableBuildBoost();
    app(PlatformSettings::class)->set(PlatformSettingKey::BuildBoostBucketName, '', User::factory()->create());
    expect(app(BoostEligibility::class)->reason(boostableApp(), BoostSize::Gb8))->toBe("Build boost isn't available right now.");

    enableBuildBoost();
    ProviderAccount::query()->whereNull('team_id')->delete();
    expect(app(BoostEligibility::class)->reason(boostableApp(), BoostSize::Gb8))->toBe("Build boost isn't available right now.");
});

it('needs a plan that includes it', function () {
    enableBuildBoost();

    expect(app(BoostEligibility::class)->reason(boostableApp(planHasBoost: false), BoostSize::Gb8))->toBe('Not included in your plan');
});

it('only builds Node apps', function () {
    enableBuildBoost();
    $app = boostableApp();
    $app->forceFill(['type' => AppType::Laravel])->save();

    expect(app(BoostEligibility::class)->reason($app, BoostSize::Gb8))->toBe('Build boost only builds Node apps.');
});

it('refuses ARM servers', function () {
    enableBuildBoost();
    $app = boostableApp();
    $app->server->forceFill(['arch' => 'aarch64'])->save();

    expect(app(BoostEligibility::class)->reason($app->fresh(), BoostSize::Gb8))->toBe("Build boost isn't available for ARM servers yet.");
});

it('needs the server facts from a first deploy', function () {
    enableBuildBoost();
    $app = boostableApp();
    $app->server->forceFill(['os_version' => null, 'arch' => null])->save();

    expect(app(BoostEligibility::class)->reason($app->fresh(), BoostSize::Gb8))->toBe("Build boost needs the server's OS version. Deploy once without it first.");
});

it('lets a team without the usage subscription spend only its free minutes', function () {
    Date::setTestNow('2026-12-09 10:00:00');
    enableBuildBoost();
    $this->billing->paymentMethod = false;
    $app = boostableApp(freeMinutes: 30);
    UsageRecord::withoutTeamScope()->create(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-12', 'quantity' => 25, 'amount' => 0]);

    expect(app(BoostEligibility::class)->freeMinutesLeft($app->team))->toBe(5)
        ->and(app(BoostEligibility::class)->reason($app, BoostSize::Gb8))->toBeNull();

    UsageRecord::withoutTeamScope()->create(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-12', 'quantity' => 5, 'amount' => 0]);

    expect(app(BoostEligibility::class)->freeMinutesLeft($app->team))->toBe(0)
        ->and(app(BoostEligibility::class)->reason($app, BoostSize::Gb8))->toBe("You've used this month's free Build boost minutes. Subscribe to keep using it.");
});

it('ignores last month\'s minutes and never goes below zero', function () {
    Date::setTestNow('2026-12-09 10:00:00');
    enableBuildBoost();
    $app = boostableApp(freeMinutes: 10);
    UsageRecord::withoutTeamScope()->create(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-11', 'quantity' => 10, 'amount' => 0]);
    expect(app(BoostEligibility::class)->freeMinutesLeft($app->team))->toBe(10);

    UsageRecord::withoutTeamScope()->create(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-12', 'quantity' => 40, 'amount' => 0]);
    expect(app(BoostEligibility::class)->freeMinutesLeft($app->team))->toBe(0);
});

it('needs Ubuntu 22.04 or 24.04 on the server', function () {
    enableBuildBoost();
    $app = boostableApp();
    $app->server->forceFill(['os_version' => '20.04'])->save();

    expect(app(BoostEligibility::class)->reason($app->fresh(), BoostSize::Gb8))->toBe('Build boost needs Ubuntu 22.04 or 24.04 on the server.');
});
