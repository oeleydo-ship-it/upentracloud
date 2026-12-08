<?php

declare(strict_types=1);

use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Jobs\ReapBuildMachines;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\Date;

/** A provider server labelled as a build machine for $ulid, created now. */
function buildServerAtProvider(string $ulid): string
{
    return app(FakeProvider::class)->createServer(new CreateServerData(
        name: "upentra-build-{$ulid}",
        region: 'fake-1',
        size: 'fake-8gb',
        userData: '',
        labels: ['upentra' => 'build-boost', 'upentra-build' => $ulid],
    ))->id;
}

/** A Ready machine for a deployment in $status, created $minutesAgo minutes ago, with its provider server. */
function liveMachine(int $minutesAgo, DeploymentStatus $status = DeploymentStatus::Building): BuildMachine
{
    $app = boostableApp();
    $deployment = Deployment::factory()->for($app, 'application')->create(['status' => $status]);
    Date::setTestNow(now()->subMinutes($minutesAgo));
    $machine = BuildMachine::withoutTeamScope()->forceCreate([
        'team_id' => $app->team_id,
        'deployment_id' => $deployment->id,
        'provider_type' => ProviderType::Fake,
        'provider_account_id' => ProviderAccount::query()->whereNull('team_id')->value('id'),
        'region' => 'fake-1',
        'size' => BoostSize::Gb8,
        'status' => BuildMachineStatus::Ready,
        'price_units_per_minute' => 1000,
    ]);
    $machine->forceFill(['provider_server_id' => buildServerAtProvider($machine->ulid)])->save();
    Date::setTestNow(now()->addMinutes($minutesAgo));

    return $machine;
}

beforeEach(function () {
    Date::setTestNow('2026-11-23 15:00:00');
    enableBuildBoost();
});

it('deletes a machine left over by a killed worker and bills nothing for it', function () {
    $machine = liveMachine(55);

    app()->call([new ReapBuildMachines, 'handle']);

    $machine->refresh();
    expect(app(FakeProvider::class)->serverCount())->toBe(0)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and($machine->reaped)->toBeTrue()
        ->and($machine->outcome)->toBe(BuildMachineOutcome::Reaped)
        ->and($machine->billed_at)->not->toBeNull()
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(0);
});

it('deletes a machine whose deployment has finished', function () {
    $machine = liveMachine(10, DeploymentStatus::Failed);

    app()->call([new ReapBuildMachines, 'handle']);

    expect($machine->fresh()->status)->toBe(BuildMachineStatus::Destroyed)
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
});

it('leaves a machine that is still building', function () {
    $machine = liveMachine(10);

    app()->call([new ReapBuildMachines, 'handle']);

    expect($machine->fresh()->status)->toBe(BuildMachineStatus::Ready)
        ->and($machine->fresh()->reaped)->toBeFalse()
        ->and(app(FakeProvider::class)->serverCount())->toBe(1);
});

it('deletes labelled provider servers with no machine once they are an hour old', function () {
    Date::setTestNow('2026-11-23 13:50:00');
    buildServerAtProvider('01JOLDORPHAN0000000000000');
    Date::setTestNow('2026-11-23 14:40:00');
    $young = buildServerAtProvider('01JYOUNGORPHAN00000000000');
    Date::setTestNow('2026-11-23 15:00:00');

    app()->call([new ReapBuildMachines, 'handle']);

    expect(app(FakeProvider::class)->serverCount())->toBe(1)
        ->and(app(FakeProvider::class)->listByLabel('upentra', 'build-boost')->first()->id)->toBe($young);
});
