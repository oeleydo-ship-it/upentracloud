<?php

declare(strict_types=1);

use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\BuildMachines;
use App\Domains\BuildBoost\Testing\FakeBuildMachineShell;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Shared\Support\LiveOutputBuffer;
use App\Models\User;
use Illuminate\Support\Sleep;

/** A deployment context for a boostable app, its output captured in $out. */
function boostContext(string &$out): DeploymentContext
{
    enableBuildBoost();
    $app = boostableApp();
    $deployment = Deployment::factory()->for($app, 'application')->create();
    $context = DeploymentContext::for($deployment);
    $context->useOutput(new LiveOutputBuffer(
        stored: fn (): string => $out,
        persist: function (string $text) use (&$out): void {
            $out = $text;
        },
        broadcast: fn (string $piece) => null,
    ));

    return $context;
}

beforeEach(function () {
    Sleep::fake();
    $this->shell = FakeBuildMachineShell::install();
});

it('creates a labelled machine of the right size, image and region, and waits until it is ready', function () {
    $out = '';
    $context = boostContext($out);

    $machine = app(BuildMachines::class)->acquire($context, BoostSize::Gb8);
    $create = app(FakeProvider::class)->lastCreate();

    expect($machine->status)->toBe(BuildMachineStatus::Ready)
        ->and($machine->ready_at)->not->toBeNull()
        ->and($machine->ipv4)->toBe(FakeProvider::IPV4)
        ->and($machine->price_units_per_minute)->toBe(1000)
        ->and($machine->private_key)->toContain('OPENSSH PRIVATE KEY')
        ->and($create->name)->toBe("upentra-build-{$machine->ulid}")
        ->and($create->size)->toBe('fake-8gb')
        ->and($create->region)->toBe('fake-1')
        ->and($create->image)->toBe('ubuntu-24.04')
        ->and($create->labels)->toBe(['upentra' => 'build-boost', 'upentra-build' => $machine->ulid])
        ->and($create->userData)->toContain('touch /var/lib/upentra-build-ready')
        ->and($create->userData)->toContain('ssh-ed25519 ');
});

it('announces the machine and its price', function () {
    $out = '';
    $context = boostContext($out);

    app(BuildMachines::class)->acquire($context, BoostSize::Gb16);
    $context->flushOutput();

    expect($out)->toContain('Starting a 16 GB build machine (Fake (local only), fake-1) at $0.02 per minute.');
});

it('waits for a free slot when the team already runs its limit', function () {
    $out = '';
    $context = boostContext($out);
    $busy = BuildMachine::withoutTeamScope()->create(['team_id' => $context->app->team_id, 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => '8gb', 'status' => BuildMachineStatus::Ready, 'price_units_per_minute' => 1000]);
    BuildMachine::withoutTeamScope()->create(['team_id' => $context->app->team_id, 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => '8gb', 'status' => BuildMachineStatus::Ready, 'price_units_per_minute' => 1000]);
    Sleep::whenFakingSleep(function () use ($busy) {
        $busy->forceFill(['status' => BuildMachineStatus::Destroyed])->save();
    });

    $machine = app(BuildMachines::class)->acquire($context, BoostSize::Gb8);
    $context->flushOutput();

    expect($out)->toContain('Waiting for a free build machine…')
        ->and($machine->status)->toBe(BuildMachineStatus::Ready);
});

it('gives up after 10 minutes when every build machine is busy', function () {
    $out = '';
    $context = boostContext($out);
    app(PlatformSettings::class)->set(PlatformSettingKey::BuildBoostPlatformLimit, 1, User::factory()->create());
    BuildMachine::withoutTeamScope()->create(['team_id' => $context->app->team_id, 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => '8gb', 'status' => BuildMachineStatus::Ready, 'price_units_per_minute' => 1000]);

    expect(fn () => app(BuildMachines::class)->acquire($context, BoostSize::Gb8))
        ->toThrow(DeploymentFailed::class, 'All build machines are busy. Nothing was charged. Deploy again in a few minutes.');
    expect(BuildMachine::withoutTeamScope()->where('status', BuildMachineStatus::Creating)->count())->toBe(0);
    Sleep::assertSleptTimes(60);
});

it('marks boot_failed when the provider refuses to create the machine', function () {
    $out = '';
    $context = boostContext($out);
    app(FakeProvider::class)->failNextCreate(new ProviderException('Droplet limit reached.'));

    expect(fn () => app(BuildMachines::class)->acquire($context, BoostSize::Gb8))
        ->toThrow(DeploymentFailed::class, "The build machine didn't start. Nothing was charged. Deploy again.");

    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($machine->outcome)->toBe(BuildMachineOutcome::BootFailed)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed);
});

it('deletes the machine and marks boot_failed when it never becomes ready', function () {
    $out = '';
    $context = boostContext($out);
    $this->shell->ready = false;

    expect(fn () => app(BuildMachines::class)->acquire($context, BoostSize::Gb8))
        ->toThrow(DeploymentFailed::class, "The build machine didn't start. Nothing was charged. Deploy again.");

    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($machine->outcome)->toBe(BuildMachineOutcome::BootFailed)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
});

it('destroys a machine once, even when the provider already lost it', function () {
    $out = '';
    $context = boostContext($out);
    $machine = app(BuildMachines::class)->acquire($context, BoostSize::Gb8);

    app(BuildMachines::class)->destroy($machine);
    app(BuildMachines::class)->destroy($machine->fresh());

    $machine->refresh();
    expect($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and($machine->destroyed_at)->not->toBeNull()
        ->and($machine->private_key)->toBeNull()
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
});
