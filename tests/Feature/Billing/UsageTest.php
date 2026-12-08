<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Jobs\AccrueManagedUsage;
use App\Domains\Billing\Jobs\RecordBandwidth;
use App\Domains\Billing\Jobs\ReportUsage;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Billing\Services\UsageMeter;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    $this->billing = FakeBillingGateway::install();
    $owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_1'])->save();
    onPlan($this->team, 'price_free'); // usage is only reported for subscribed teams
});

/** A managed server at $6.00/month, created at $createdAt. */
function managed(Team $team, string $createdAt, array $attributes = []): Server
{
    $server = Server::factory()->ready()->create(['team_id' => $team->id, 'mode' => ServerMode::Managed]);
    $server->forceFill(['provider_server_id' => 'vm-'.$server->id, 'hourly_price' => '0.00822', 'monthly_cap' => '6.00', 'hourly_cost' => '0.00700', 'monthly_cost' => '5.00', 'created_at' => $createdAt, ...$attributes])->save();

    return $server;
}

function accrue(string $hour): void
{
    (new AccrueManagedUsage)->handle(Date::parse($hour));
}

function units(Server $server): array
{
    return UsageRecord::withoutTeamScope()->where('server_id', $server->id)->where('kind', 'managed_hour')->orderBy('hour_at')->pluck('amount')->all();
}

it('records one exact charge per managed server per hour, even when run twice', function () {
    $server = managed($this->team, '2026-11-23 09:50:00');

    accrue('2026-11-23 09:00:00');
    accrue('2026-11-23 09:00:00');
    accrue('2026-11-23 10:00:00');

    $records = UsageRecord::withoutTeamScope()->where('server_id', $server->id)->orderBy('hour_at')->get();
    expect($records->pluck('amount')->all())->toBe([822, 822])
        ->and($records->first()->period)->toBe('2026-11')
        ->and($records->first()->team_id)->toBe($this->team->id);
});

it('charges the hour a server is deleted in, but not hours after', function () {
    $server = managed($this->team, '2026-11-23 08:00:00');
    $server->forceFill(['status' => ServerStatus::Deleted, 'deleted_at' => '2026-11-23 10:10:00'])->save();

    accrue('2026-11-23 10:00:00');
    accrue('2026-11-23 11:00:00');

    expect(units($server))->toBe([822]);
});

it('never charges more than the monthly cap and restarts it each month', function () {
    $server = managed($this->team, '2026-10-31 00:00:00', ['monthly_cap' => '0.02']); // 2000 units

    accrue('2026-11-01 00:00:00');
    accrue('2026-11-01 01:00:00');
    accrue('2026-11-01 02:00:00'); // 822 + 822 + 356 = 2000
    accrue('2026-11-01 03:00:00'); // nothing left

    expect(units($server))->toBe([822, 822, 356]);

    accrue('2026-12-01 00:00:00');
    expect(units($server))->toBe([822, 822, 356, 822]);
});

it('charges only managed servers that exist at the provider', function () {
    $own = Server::factory()->ready()->create(['team_id' => $this->team->id, 'mode' => ServerMode::OwnProvider]);
    $own->forceFill(['provider_server_id' => 'vm-x', 'created_at' => '2026-11-23 08:00:00'])->save();
    $byo = Server::factory()->byo()->create(['team_id' => $this->team->id]);
    $byo->forceFill(['created_at' => '2026-11-23 08:00:00'])->save();
    $failed = managed($this->team, '2026-11-23 08:00:00', ['provider_server_id' => null, 'status' => ServerStatus::Failed]);

    accrue('2026-11-23 10:00:00');

    expect(UsageRecord::withoutTeamScope()->count())->toBe(0);
});

it('reports each charge once with its ulid, retrying failures', function () {
    $server = managed($this->team, '2026-11-23 08:00:00');
    accrue('2026-11-23 09:00:00');
    accrue('2026-11-23 10:00:00');
    [$first, $second] = UsageRecord::withoutTeamScope()->orderBy('hour_at')->get()->all();
    $this->billing->failing = [$second->ulid];

    (new ReportUsage)->handle(app(BillingGateway::class));
    (new ReportUsage)->handle(app(BillingGateway::class));

    expect($this->billing->reported)->toBe([['team' => $this->team->id, 'units' => 822, 'identifier' => $first->ulid, 'at' => '2026-11-23 09:00:00']])
        ->and($first->fresh()->reported_at)->not->toBeNull()
        ->and($second->fresh()->reported_at)->toBeNull();

    $this->billing->failing = [];
    (new ReportUsage)->handle(app(BillingGateway::class));
    expect($second->fresh()->reported_at)->not->toBeNull()
        ->and(count($this->billing->reported))->toBe(2);
});

it('waits to report until the team is a Stripe customer', function () {
    $this->team->forceFill(['stripe_id' => null])->save();
    managed($this->team, '2026-11-23 08:00:00');
    accrue('2026-11-23 09:00:00');

    (new ReportUsage)->handle(app(BillingGateway::class));

    expect($this->billing->reported)->toBe([])->and(UsageRecord::withoutTeamScope()->whereNull('reported_at')->count())->toBe(1);
});

it('tracks daily bandwidth per server from the metric rollups', function () {
    $server = managed($this->team, '2026-11-20 00:00:00');
    foreach (['2026-11-22 00:00:00', '2026-11-22 23:55:00', '2026-11-23 00:00:00'] as $at) {
        ServerMetricRollup::query()->create([
            'server_id' => $server->id, 'resolution' => '5m', 'bucket_at' => $at, 'cpu_avg' => 1, 'cpu_max' => 1,
            'memory_used_avg_mb' => 1, 'memory_total_mb' => 1, 'disk_used_gb' => 1, 'disk_total_gb' => 1, 'net_rx_bps' => 100, 'net_tx_bps' => 50,
        ]);
    }

    (new RecordBandwidth)->handle(Date::parse('2026-11-22'));
    (new RecordBandwidth)->handle(Date::parse('2026-11-22'));

    $row = UsageRecord::withoutTeamScope()->where('kind', 'bandwidth')->sole();
    expect($row->quantity)->toBe(2 * 150 * 300)->and($row->amount)->toBe(0)->and($row->hour_at->toDateTimeString())->toBe('2026-11-22 00:00:00');
});

it('summarises this month for the billing page', function () {
    Date::setTestNow('2026-11-23 12:00:00');
    $server = managed($this->team, '2026-11-23 08:00:00');
    Application::factory()->create(['server_id' => $server->id, 'team_id' => $this->team->id]);
    accrue('2026-11-23 09:00:00');
    accrue('2026-11-23 10:00:00');

    expect(app(UsageMeter::class)->currentMonth($this->team))->toBe([
        'managed' => '0.02', 'servers' => 1, 'apps' => 1, 'deploys' => 0, 'members' => 1, 'bandwidthBytes' => 0,
        'boost' => '0.00', 'boostMinutes' => 0, 'boostFreeLeft' => 0,
    ]);
});

it('reports usage only for teams with a valid subscription, keeping the rest for later', function () {
    $other = Team::factory()->create(['stripe_id' => 'cus_2']); // a customer with no subscription
    managed($other, '2026-11-23 08:00:00');
    accrue('2026-11-23 09:00:00');

    (new ReportUsage)->handle(app(BillingGateway::class));

    expect($this->billing->reported)->toBe([])
        ->and(UsageRecord::withoutTeamScope()->whereNull('reported_at')->count())->toBe(1);
});

it('catches up on hours missed while the scheduler was down, up to two days back', function () {
    $server = managed($this->team, '2026-11-20 00:00:00');
    Date::setTestNow('2026-11-23 12:05:00');

    (new AccrueManagedUsage)->handle();

    $hours = UsageRecord::withoutTeamScope()->where('server_id', $server->id)->orderBy('hour_at')->pluck('hour_at');
    expect($hours)->toHaveCount(48)
        ->and($hours->first()->format('Y-m-d H:i'))->toBe('2026-11-21 12:00')
        ->and($hours->last()->format('Y-m-d H:i'))->toBe('2026-11-23 11:00');
});

it('starts the catch-up after the last hour it finished', function () {
    $server = managed($this->team, '2026-11-20 00:00:00');
    Date::setTestNow('2026-11-23 12:05:00');
    (new AccrueManagedUsage)->handle();
    UsageRecord::withoutTeamScope()->where('server_id', $server->id)->where('hour_at', '<', '2026-11-23 11:00:00')->delete();

    Date::setTestNow('2026-11-23 13:05:00');
    (new AccrueManagedUsage)->handle();

    expect(units($server))->toBe([822, 822]);
});

it('reports Build boost minutes with their ulid', function () {
    $record = UsageRecord::withoutTeamScope()->forceCreate(['team_id' => $this->team->id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-11', 'hour_at' => '2026-11-23 14:00:00', 'quantity' => 6, 'amount' => 6000]);

    (new ReportUsage)->handle(app(BillingGateway::class));

    expect($this->billing->reported)->toBe([['team' => $this->team->id, 'units' => 6000, 'identifier' => $record->ulid, 'at' => '2026-11-23 14:00:00']])
        ->and($record->fresh()->reported_at)->not->toBeNull();
});

it('shows this month\'s Build boost minutes and cost', function () {
    Date::setTestNow('2026-11-23 15:00:00');
    UsageRecord::withoutTeamScope()->forceCreate(['team_id' => $this->team->id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-11', 'hour_at' => '2026-11-23 14:00:00', 'quantity' => 6, 'amount' => 6000]);

    $usage = app(UsageMeter::class)->currentMonth($this->team);

    expect($usage['boostMinutes'])->toBe(6)->and($usage['boost'])->toBe('0.06');
});
