<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\BuildBoostBilling;
use App\Domains\Providers\Enums\ProviderType;
use Illuminate\Support\Facades\Date;

/** A deleted build machine that ran $minutes minutes, ending at 14:37 on 23 Nov 2026. */
function usedMachine(Application $app, int $minutes, BuildMachineOutcome $outcome = BuildMachineOutcome::Succeeded): BuildMachine
{
    $destroyed = Date::parse('2026-11-23 14:37:00');

    return BuildMachine::withoutTeamScope()->forceCreate([
        'team_id' => $app->team_id,
        'provider_type' => ProviderType::Fake,
        'region' => 'fake-1',
        'size' => BoostSize::Gb8,
        'status' => BuildMachineStatus::Destroyed,
        'outcome' => $outcome,
        'price_units_per_minute' => 1000,
        'created_at' => $destroyed->copy()->subMinutes($minutes),
        'destroyed_at' => $destroyed,
    ]);
}

beforeEach(fn () => Date::setTestNow('2026-11-23 15:00:00'));

it('bills the minutes a machine ran at its price', function () {
    $machine = usedMachine(boostableApp(), 6);

    $record = app(BuildBoostBilling::class)->record($machine);

    expect($record->kind)->toBe(UsageRecord::BUILD_BOOST)
        ->and($record->team_id)->toBe($machine->team_id)
        ->and($record->quantity)->toBe(6)
        ->and($record->amount)->toBe(6000)
        ->and($record->period)->toBe('2026-11')
        ->and($record->hour_at->toDateTimeString())->toBe('2026-11-23 14:00:00')
        ->and($machine->fresh()->billed_at)->not->toBeNull();
});

it('takes the plan free minutes left off the bill', function () {
    $app = boostableApp(freeMinutes: 30);
    UsageRecord::withoutTeamScope()->forceCreate(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-11', 'hour_at' => '2026-11-20 10:00:00', 'quantity' => 28, 'amount' => 0]);

    $record = app(BuildBoostBilling::class)->record(usedMachine($app, 6));

    expect($record->quantity)->toBe(6)->and($record->amount)->toBe(4 * 1000);
});

it('bills a machine once', function () {
    $machine = usedMachine(boostableApp(), 6);

    app(BuildBoostBilling::class)->record($machine);
    $again = app(BuildBoostBilling::class)->record($machine->fresh());

    expect($again)->toBeNull()
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(1);
});

it('does not bill a machine that never booted, but marks it settled', function () {
    $machine = usedMachine(boostableApp(), 4, BuildMachineOutcome::BootFailed);

    expect(app(BuildBoostBilling::class)->record($machine))->toBeNull()
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(0)
        ->and($machine->fresh()->billed_at)->not->toBeNull();
});

it('never bills minutes past the free allowance to a team without a payment method', function () {
    $app = boostableApp(freeMinutes: 30);
    FakeBillingGateway::install()->paymentMethod = false;
    UsageRecord::withoutTeamScope()->forceCreate(['team_id' => $app->team_id, 'kind' => UsageRecord::BUILD_BOOST, 'period' => '2026-11', 'hour_at' => '2026-11-20 10:00:00', 'quantity' => 29, 'amount' => 0]);

    $record = app(BuildBoostBilling::class)->record(usedMachine($app, 30));

    expect($record->quantity)->toBe(30)->and($record->amount)->toBe(0);
});
