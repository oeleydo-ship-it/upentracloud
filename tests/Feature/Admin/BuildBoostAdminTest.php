<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Plan;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;

function buildBoostSettingsPayload(array $overrides = []): array
{
    return [
        'enabled' => true,
        'provider' => 'hetzner',
        'price_8gb' => '0.012',
        'price_16gb' => '0.025',
        'team_limit' => 3,
        'platform_limit' => 12,
        'bucket_endpoint' => 'https://acct.r2.cloudflarestorage.com',
        'bucket_region' => 'auto',
        'bucket_name' => 'upentra-builds',
        'bucket_key' => 'key-id',
        'bucket_secret' => 'bucket-secret-value',
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
});

it('saves the Build boost settings with the bucket secret encrypted and never sent back', function () {
    $this->actingAs($this->admin)->put('/admin/settings/build-boost', buildBoostSettingsPayload())->assertSessionHasNoErrors();

    $settings = app(PlatformSettings::class);
    $raw = $settings->get(PlatformSettingKey::BuildBoostBucketSecret);
    expect((bool) $settings->get(PlatformSettingKey::BuildBoostEnabled))->toBeTrue()
        ->and($settings->get(PlatformSettingKey::BuildBoostProvider))->toBe('hetzner')
        ->and((string) $settings->get(PlatformSettingKey::BuildBoostPrice8gb))->toBe('0.012')
        ->and((int) $settings->get(PlatformSettingKey::BuildBoostTeamLimit))->toBe(3)
        ->and($raw)->not->toBe('bucket-secret-value')
        ->and(Crypt::decryptString($raw))->toBe('bucket-secret-value');

    $this->actingAs($this->admin)->get('/admin/settings')->assertInertia(fn (Assert $page) => $page
        ->where('buildBoost.enabled', true)
        ->where('buildBoost.provider', 'hetzner')
        ->where('buildBoost.has_bucket_secret', true)
        ->missing('buildBoost.bucket_secret')
        ->etc());

    // Leaving the secret empty keeps the saved one.
    $this->actingAs($this->admin)->put('/admin/settings/build-boost', buildBoostSettingsPayload(['bucket_secret' => '']))->assertSessionHasNoErrors();
    expect(Crypt::decryptString($settings->get(PlatformSettingKey::BuildBoostBucketSecret)))->toBe('bucket-secret-value');
});

it('only offers providers billed by the hour', function () {
    $this->actingAs($this->admin)->put('/admin/settings/build-boost', buildBoostSettingsPayload(['provider' => 'contabo']))
        ->assertSessionHasErrors('provider');
});

it('saves Build boost and its free minutes on a plan', function () {
    $pro = Plan::query()->where('slug', 'pro')->sole();

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", [
        'name' => 'Pro', 'max_servers' => 5, 'max_apps' => 20, 'max_deploys_per_month' => null, 'max_members' => 5,
        'is_active' => true, 'build_boost' => true, 'build_boost_free_minutes' => 60,
    ])->assertSessionHasNoErrors();

    $pro->refresh();
    expect($pro->build_boost)->toBeTrue()->and($pro->build_boost_free_minutes)->toBe(60);

    $this->actingAs($this->admin)->get('/admin/plans')->assertInertia(fn (Assert $page) => $page
        ->where('plans', fn ($plans) => collect($plans)->firstWhere('slug', 'pro')['buildBoostFreeMinutes'] === 60)
        ->etc());
});

it('lists live build machines and how many were reaped in the last day', function () {
    $app = boostableApp();
    $machine = fn (array $attributes) => BuildMachine::withoutTeamScope()->forceCreate([
        'team_id' => $app->team_id, 'provider_type' => ProviderType::Hetzner, 'region' => 'fsn1', 'size' => BoostSize::Gb8,
        'price_units_per_minute' => 1000, ...$attributes,
    ]);
    $live = $machine(['status' => BuildMachineStatus::Ready]);
    $machine(['status' => BuildMachineStatus::Destroyed, 'outcome' => BuildMachineOutcome::Reaped, 'reaped' => true, 'destroyed_at' => now()]);
    $machine(['status' => BuildMachineStatus::Destroyed, 'outcome' => BuildMachineOutcome::Reaped, 'reaped' => true, 'created_at' => now()->subDays(3), 'destroyed_at' => now()->subDays(3)]);

    $this->actingAs($this->admin)->get('/admin/build-machines')->assertInertia(fn (Assert $page) => $page
        ->component('admin/build-machines')
        ->has('live', 1)
        ->where('live.0.ulid', $live->ulid)
        ->where('live.0.size', '8 GB')
        ->has('recent', 1)
        ->where('reapedLastDay', 1));
});

it('keeps Build boost admin pages for super admins', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->get('/admin/build-machines')->assertForbidden();
    $this->actingAs($user)->put('/admin/settings/build-boost', buildBoostSettingsPayload())->assertForbidden();
    $this->actingAs($user)->post('/admin/settings/build-boost/test')->assertForbidden();
});
