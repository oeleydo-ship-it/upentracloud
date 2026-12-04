<?php

declare(strict_types=1);

use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Provisioning\Steps\CreateProviderServer;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;

function seedFakeCatalog(): void
{
    ProviderRegion::query()->create(['provider_type' => 'fake', 'slug' => 'fake-1', 'name' => 'Fake one', 'available' => true]);
    ProviderRegion::query()->create(['provider_type' => 'fake', 'slug' => 'fake-3', 'name' => 'Gone', 'available' => false]);
    ProviderSize::query()->create([
        'provider_type' => 'fake', 'slug' => 'small', 'name' => '1 vCPU · 1 GB', 'cpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 25,
        'price_hourly' => '0.00744', 'price_monthly' => '5.00', 'currency' => 'USD', 'regions' => ['fake-1'], 'available' => true,
    ]);
}

/** @return array{0: User, 1: ProviderAccount} */
function ownerWithAccount(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $account = ProviderAccount::query()->create([
        'team_id' => $owner->current_team_id, 'type' => ProviderType::Fake, 'name' => 'Mine', 'credentials' => ['token' => 't'],
    ]);

    return [$owner, $account];
}

beforeEach(function () {
    seedFakeCatalog();
    Bus::fake([CreateProviderServer::class]);
});

it('creates an own-provider server, generates its key, snapshots cost and starts provisioning', function () {
    [$owner, $account] = ownerWithAccount();

    $this->actingAs($owner)->post('/servers', [
        'mode' => 'own_provider', 'name' => 'web-1', 'provider_account' => $account->ulid, 'region' => 'fake-1', 'size' => 'small',
    ])->assertRedirect();

    $server = Server::withoutTeamScope()->sole();
    expect($server->team_id)->toBe($owner->current_team_id)
        ->and($server->mode)->toBe(ServerMode::OwnProvider)
        ->and($server->provider_type)->toBe(ProviderType::Fake)
        ->and($server->provider_account_id)->toBe($account->id)
        ->and($server->status)->toBe(ServerStatus::Pending)
        ->and($server->monthly_cost)->toBe('5.00')
        ->and($server->hourly_cost)->toBe('0.00744')
        ->and($server->sshKey?->public_key)->toStartWith('ssh-ed25519 ');
    Bus::assertChained(ProvisioningPipeline::STEPS);
});

it('creates a managed server in the platform account', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $platform = ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);
    FakeBillingGateway::install();
    ManagedServerPlan::query()->create(['name' => 'Small', 'provider_type' => 'fake', 'size_slug' => 'small', 'price_monthly' => '6.00', 'stripe_price_id' => 'price_small', 'is_active' => true]);

    $this->actingAs($owner)->post('/servers', [
        'mode' => 'managed', 'name' => 'web-1', 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => 'small',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(Server::withoutTeamScope()->sole()->provider_account_id)->toBe($platform->id);
});

it('refuses managed servers when no platform account exists', function () {
    $owner = User::factory()->withPersonalTeam()->create();

    $this->actingAs($owner)->post('/servers', [
        'mode' => 'managed', 'name' => 'web-1', 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => 'small',
    ])->assertSessionHasErrors(['provider_type' => "Managed servers on Fake (local only) aren't available right now."]);
});

it('refuses a mode that is switched off but keeps existing servers working', function () {
    [$owner, $account] = ownerWithAccount();
    $existing = Server::factory()->create(['team_id' => $owner->current_team_id, 'provider_account_id' => $account->id]);
    $admin = User::factory()->superAdmin()->create();
    app(PlatformSettings::class)->set(PlatformSettingKey::OwnProviderServersEnabled, false, $admin);

    $this->actingAs($owner)->post('/servers', [
        'mode' => 'own_provider', 'name' => 'web-2', 'provider_account' => $account->ulid, 'region' => 'fake-1', 'size' => 'small',
    ])->assertSessionHasErrors(['mode' => 'This way of adding servers is turned off right now.']);

    $this->actingAs($owner)->get("/servers/{$existing->ulid}")->assertOk();
});

it('rejects a region or size that is not offered', function () {
    [$owner, $account] = ownerWithAccount();
    $base = ['mode' => 'own_provider', 'name' => 'web-1', 'provider_account' => $account->ulid];

    $this->actingAs($owner)->post('/servers', [...$base, 'region' => 'fake-3', 'size' => 'small'])
        ->assertSessionHasErrors(['region' => 'That region isn\'t available.']);
    $this->actingAs($owner)->post('/servers', [...$base, 'region' => 'fake-1', 'size' => 'huge'])
        ->assertSessionHasErrors(['size' => 'That size isn\'t offered in this region.']);
});

it("refuses another team's provider account", function () {
    [$owner] = ownerWithAccount();
    [, $theirs] = ownerWithAccount();

    $this->actingAs($owner)->post('/servers', [
        'mode' => 'own_provider', 'name' => 'web-1', 'provider_account' => $theirs->ulid, 'region' => 'fake-1', 'size' => 'small',
    ])->assertSessionHasErrors(['provider_account' => 'Choose one of your provider accounts.']);

    expect(Server::withoutTeamScope()->count())->toBe(0);
});

it('requires a hostname-safe name that is unique in the team', function () {
    [$owner, $account] = ownerWithAccount();
    Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'taken']);
    $base = ['mode' => 'own_provider', 'provider_account' => $account->ulid, 'region' => 'fake-1', 'size' => 'small'];

    foreach (['Web Server', 'web_1', '-web', str_repeat('a', 64), 'taken'] as $bad) {
        $this->actingAs($owner)->post('/servers', [...$base, 'name' => $bad])->assertSessionHasErrors('name');
    }
});

it('requires the manage servers permission', function () {
    [$owner, $account] = ownerWithAccount();
    $dev = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $dev->forceFill(['current_team_id' => $owner->current_team_id])->save();

    $this->actingAs($dev)->post('/servers', [
        'mode' => 'own_provider', 'name' => 'web-1', 'provider_account' => $account->ulid, 'region' => 'fake-1', 'size' => 'small',
    ])->assertForbidden();
});

it('offers only enabled modes on the create page', function () {
    [$owner] = ownerWithAccount();
    app(PlatformSettings::class)->set(PlatformSettingKey::ByoServersEnabled, false, User::factory()->superAdmin()->create());

    $this->actingAs($owner)->get('/servers/create')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('servers/create')
        ->where('modes.byo', false)
        ->where('modes.ownProvider', true)
        ->where('modes.managed', false)
        ->has('providerAccounts', 1)
        ->has('catalog.fake.sizes', 1));
});

it('refuses private or reserved addresses for BYO servers unless explicitly allowed', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    config(['servers.allow_private_byo_addresses' => false]);

    foreach (['10.0.0.5', '192.168.1.10', '127.0.0.1', '169.254.169.254', '172.19.0.7'] as $ip) {
        $this->actingAs($owner)->post('/servers', ['mode' => 'byo', 'name' => 'box', 'ipv4' => $ip])
            ->assertSessionHasErrors(['ipv4' => 'Enter the server\'s public IPv4 address.']);
    }
});

it('enforces unique names per team in the database too', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'web']);

    expect(fn () => Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'web']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('lets a name be reused after the old server was deleted', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $old = Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'web']);
    $old->delete();

    expect(Server::factory()->create(['team_id' => $owner->current_team_id, 'name' => 'web'])->exists)->toBeTrue();
});
