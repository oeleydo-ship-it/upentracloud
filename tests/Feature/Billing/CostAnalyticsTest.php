<?php

declare(strict_types=1);

use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Billing\Services\CostAnalytics;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Date::setTestNow('2026-11-11 00:00:00'); // 240 hours into November
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = $this->owner->currentTeam;
});

function costManagedServer(object $test, array $attributes = []): Server
{
    return Server::factory()->ready()->create([
        'team_id' => $test->team->id, 'mode' => ServerMode::Managed, 'provider_server_id' => '1',
        'hourly_price' => '0.02000', 'monthly_cap' => '12.00', 'created_at' => '2026-10-01 00:00:00', ...$attributes,
    ]);
}

function costUsage(Server $server, string $hour, int $amount, string $kind = UsageRecord::MANAGED_HOUR, int $quantity = 1): void
{
    UsageRecord::withoutTeamScope()->insert([
        'ulid' => (string) str()->ulid(), 'team_id' => $server->team_id, 'server_id' => $server->id, 'kind' => $kind,
        'period' => substr($hour, 0, 7), 'hour_at' => $hour, 'quantity' => $quantity, 'amount' => $amount,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('counts started hours like providers bill', function () {
    $at = fn (string $t) => Date::parse($t);
    expect(CostAnalytics::hours($at('2026-11-01 00:00'), $at('2026-11-01 00:00')))->toBe(0)
        ->and(CostAnalytics::hours($at('2026-11-01 00:00'), $at('2026-11-01 00:01')))->toBe(1)
        ->and(CostAnalytics::hours($at('2026-11-01 00:00'), $at('2026-11-01 02:00')))->toBe(2);
});

it('uses billed usage for managed servers and list prices for own-provider servers', function () {
    $managed = costManagedServer($this, ['name' => 'a-managed']);
    costUsage($managed, '2026-11-01 00:00:00', 2000);
    costUsage($managed, '2026-11-01 01:00:00', 2000);
    costUsage($managed, '2026-11-02 00:00:00', 0, UsageRecord::BANDWIDTH, 5_000_000);
    costUsage($managed, '2026-10-31 23:00:00', 2000); // October

    $own = Server::factory()->ready()->create([
        'team_id' => $this->team->id, 'name' => 'b-own', 'mode' => ServerMode::OwnProvider, 'provider_type' => ProviderType::Hetzner,
        'hourly_cost' => '0.01000', 'monthly_cost' => '5.00', 'created_at' => '2026-11-05 12:30:00',
    ]);
    // 5 Nov 12:30 → 11 Nov 00:00 is 131.5 h → 132 started hours × $0.01 = $1.32; full month capped at $5.
    Server::factory()->byo()->ready()->create(['team_id' => $this->team->id, 'name' => 'c-byo', 'created_at' => '2026-11-01']);
    $gone = Server::factory()->ready()->create([
        'team_id' => $this->team->id, 'name' => 'd-gone', 'mode' => ServerMode::OwnProvider,
        'hourly_cost' => '0.10000', 'monthly_cost' => '50.00', 'created_at' => '2026-10-20 00:00:00',
    ]);
    $gone->forceFill(['deleted_at' => '2026-11-02 00:00:00'])->saveQuietly(); // 24 h in November
    Server::factory()->create(['mode' => ServerMode::OwnProvider, 'hourly_cost' => '9.00000']); // another team

    $month = app(CostAnalytics::class)->month($this->team, '2026-11');
    $rows = collect($month['servers'])->keyBy('name');

    expect($month['isCurrent'])->toBeTrue()
        ->and($rows)->toHaveCount(4)
        ->and($rows['a-managed'])->toMatchArray(['source' => 'upentra', 'hours' => 2, 'toDate' => 0.04, 'bandwidthBytes' => 5_000_000])
        // 0.04 billed + 480 remaining hours × 0.02 = 9.64, under the $12 cap
        ->and($rows['a-managed']['projected'])->toBe(9.64)
        ->and($rows['b-own'])->toMatchArray(['source' => 'provider', 'hours' => 132, 'toDate' => 1.32, 'projected' => 5.0])
        ->and($rows['c-byo'])->toMatchArray(['source' => 'untracked', 'toDate' => null])
        ->and($rows['d-gone'])->toMatchArray(['deleted' => true, 'hours' => 24, 'toDate' => 2.4, 'projected' => 2.4])
        ->and($month['totals']['billedToDate'])->toBe(0.04)
        ->and($month['totals']['providerToDate'])->toBe(3.72);

    $october = app(CostAnalytics::class)->month($this->team, '2026-10');
    expect($october['isCurrent'])->toBeFalse()
        ->and(collect($october['servers'])->firstWhere('name', 'a-managed')['toDate'])->toBe(0.02);
});

it('shows the cost page to owners and admins only, with team-only DigitalOcean balances', function () {
    Http::fake(['api.digitalocean.com/v2/customers/my/balance' => Http::response([
        'month_to_date_balance' => '23.44', 'account_balance' => '12.23', 'month_to_date_usage' => '11.21', 'generated_at' => '2026-11-11T00:00:00Z',
    ])]);
    ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::DigitalOcean, 'name' => 'Mine', 'credentials' => ['token' => 'dop_v1_x']]);
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::DigitalOcean, 'name' => 'Platform', 'credentials' => ['token' => 'dop_v1_p']]);
    $other = User::factory()->withPersonalTeam()->create();
    ProviderAccount::query()->create(['team_id' => $other->current_team_id, 'type' => ProviderType::DigitalOcean, 'name' => 'Theirs', 'credentials' => ['token' => 'dop_v1_t']]);
    costManagedServer($this);
    Cache::flush();

    $this->actingAs($this->owner)->get(route('costs.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('costs/index')
            ->where('month.period', '2026-11')
            ->has('history', 6)
            ->has('periods', 6)
            ->has('digitalOcean', 1)
            ->where('digitalOcean.0.name', 'Mine')
            ->where('digitalOcean.0.balance.monthToDateUsage', '11.21'));

    $this->actingAs($this->owner)->get(route('costs.index', ['month' => '2026-10']))
        ->assertInertia(fn (Assert $page) => $page->where('month.period', '2026-10'));
    $this->actingAs($this->owner)->get(route('costs.index', ['month' => '2020-01']))->assertSessionHasErrors('month');

    $server = Server::withoutTeamScope()->where('team_id', $this->team->id)->firstOrFail();
    $this->actingAs(serverMember($server, TeamRole::Developer))->get(route('costs.index'))->assertForbidden();
    $this->actingAs(serverMember($server, TeamRole::Admin))->get(route('costs.index'))->assertOk();
});

it('shows a missing balance instead of failing when DigitalOcean refuses', function () {
    Http::fake(['api.digitalocean.com/*' => Http::response(['message' => 'forbidden'], 403)]);
    ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::DigitalOcean, 'name' => 'Mine', 'credentials' => ['token' => 'dop_v1_x']]);
    Cache::flush();

    $this->actingAs($this->owner)->get(route('costs.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('digitalOcean.0.balance', null));
});
