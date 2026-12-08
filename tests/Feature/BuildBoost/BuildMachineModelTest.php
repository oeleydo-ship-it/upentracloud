<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Providers\Enums\ProviderType;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

function buildMachine(array $attributes = []): BuildMachine
{
    $app = Application::factory()->create();
    $deployment = Deployment::factory()->for($app, 'application')->create();

    return BuildMachine::withoutTeamScope()->create([
        'team_id' => $app->team_id,
        'deployment_id' => $deployment->id,
        'provider_type' => ProviderType::Fake,
        'region' => 'fake-1',
        'size' => BoostSize::Gb8,
        'status' => BuildMachineStatus::Creating,
        'price_units_per_minute' => 1000,
        ...$attributes,
    ]);
}

it('rounds machine time up to whole minutes, at least 1 and at most 45', function (int $seconds, int $minutes) {
    Date::setTestNow('2026-12-09 10:00:00');
    $machine = buildMachine();
    $machine->forceFill(['created_at' => now(), 'destroyed_at' => now()->addSeconds($seconds)])->save();

    expect($machine->fresh()->minutesUsed())->toBe($minutes);
})->with([[10, 1], [241, 5], [300, 5], [10800, 45]]);

it('keeps the one-off private key encrypted at rest', function () {
    $machine = buildMachine(['private_key' => 'PRIVATE-KEY-MATERIAL']);

    expect(DB::table('build_machines')->where('id', $machine->id)->value('private_key'))->not->toContain('PRIVATE-KEY-MATERIAL')
        ->and($machine->fresh()->private_key)->toBe('PRIVATE-KEY-MATERIAL');
});

it('lists machines that are not destroyed as live', function () {
    $live = buildMachine();
    buildMachine(['status' => BuildMachineStatus::Destroyed]);

    expect(BuildMachine::withoutTeamScope()->live()->pluck('id')->all())->toBe([$live->id]);
});

it('stores a boost size on apps and deployments', function () {
    $app = Application::factory()->create();
    $app->forceFill(['build_boost' => BoostSize::Gb16])->save();

    expect($app->fresh()->build_boost)->toBe(BoostSize::Gb16)
        ->and(Application::factory()->create()->build_boost)->toBeNull();
});
