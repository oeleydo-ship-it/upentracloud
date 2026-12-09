<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Testing\FakeBuildMachineShell;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const BOOST_SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** The customer's server: a Next.js repo with a pnpm lockfile. */
function boostServer(string $arch = 'x86_64'): FakeSshService
{
    $package = ['scripts' => ['start' => 'next start', 'build' => 'next build']];
    $detect = '::files:: '.base64_encode("package.json\npnpm-lock.yaml\n")."\n"
        .'::package:: '.base64_encode((string) json_encode($package))."\n"
        ."::osversion:: 24.04\n::arch:: {$arch}\n::servernode:: 22\n::pm:: ".base64_encode("pnpm 9.12.0\n")."\n";

    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: abc1234\n::message:: Go\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, $detect, false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

/** A build machine whose pack step reports the archive checksum. */
function boostMachine(): FakeBuildMachineShell
{
    return FakeBuildMachineShell::install()
        ->respondTo('/tar -czf/', new CommandResult(0, '::sha256:: '.BOOST_SHA."\n", false));
}

function boostedApp(?BoostSize $size = BoostSize::Gb8): Application
{
    enableBuildBoost();
    $app = boostableApp();
    $app->forceFill(['build_boost' => $size])->save();
    $app->production()->variables()->create(['key' => 'API_TOKEN', 'value' => 's3cr3t-value-123']);

    return $app->fresh();
}

beforeEach(function () {
    Sleep::fake();
    Http::fake(['acct.r2.cloudflarestorage.com/*' => Http::response('', 204)]);
});

it('builds a boosted node app on a build machine and ships it', function () {
    $server = boostServer();
    $machineShell = boostMachine();
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $deployment->refresh();
    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($deployment->status)->toBe(DeploymentStatus::Completed)
        ->and($deployment->build_boost)->toBe(BoostSize::Gb8)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and($machine->outcome)->toBe(BuildMachineOutcome::Succeeded)
        ->and($machine->deployment_id)->toBe($deployment->id)
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
    $machineShell->assertRanScriptContaining('pnpm install --frozen-lockfile');
    $machineShell->assertRanScriptContaining("'pnpm' run build");
    $machineShell->assertRanScriptContaining('git clone --depth 50');
    $server->assertRanScriptContaining(BOOST_SHA);
    expect(collect($server->scripts)->pluck('script')->contains(fn (string $s) => str_contains($s, 'pnpm install --frozen-lockfile')))->toBeFalse();
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), "/build-boost/{$app->team->ulid}/{$machine->ulid}.tar.gz"));
});

it('uploads env and deploy key as 0600 files and never puts them in a script', function () {
    boostServer();
    $machineShell = boostMachine();
    $app = boostedApp();

    app(QueueDeployment::class)->handle($app, 'manual');

    $uploads = collect($machineShell->uploads)->keyBy('path');
    expect($uploads['/root/build/shared/.env.node']['mode'])->toBe(0600)
        ->and($uploads['/root/build/shared/.env.node']['contents'])->toContain('s3cr3t-value-123')
        ->and($uploads['/root/build/.deploy_key']['mode'])->toBe(0600)
        ->and(collect($machineShell->scripts)->contains(fn (string $s) => str_contains($s, 's3cr3t-value-123') || str_contains($s, $app->deploy_key_private)))->toBeFalse();
});

it('destroys the machine when the build fails and marks build_failed', function () {
    boostServer();
    boostMachine()->respondTo('/run build/', new CommandResult(1, "Type error in page.tsx\n", false));
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe('The build failed. See the Building output.')
        ->and($machine->outcome)->toBe(BuildMachineOutcome::BuildFailed)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
});

it('says the build needs the server database on ECONNREFUSED 127.0.0.1:5432', function () {
    boostServer();
    boostMachine()->respondTo('/run build/', new CommandResult(1, "Error: connect ECONNREFUSED 127.0.0.1:5432\n", false));
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe("This build connects to your server's database, which the build machine can't reach. Move migrations and seeds to Post-deploy commands, or turn Build boost off for this app.")
        ->and(BuildMachine::withoutTeamScope()->sole()->outcome)->toBe(BuildMachineOutcome::BuildFailed);
});

it('suggests 16 GB when an 8 GB build runs out of memory', function () {
    boostServer();
    boostMachine()->respondTo('/run build/', new CommandResult(137, "Killed\n", false));
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toContain('ran out of memory')
        ->toContain('Try Build boost 16 GB.');
});

it('says even 16 GB was not enough when a 16 GB build runs out of memory', function () {
    boostServer();
    boostMachine()->respondTo('/run build/', new CommandResult(137, "Killed\n", false));
    $app = boostedApp(BoostSize::Gb16);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toContain("Even 16 GB wasn't enough. Try a Build command that builds one package at a time.");
});

it('marks transfer_failed when the checksum differs', function () {
    boostServer()->respondTo('/sha256sum -c/', new CommandResult(4, "checksum mismatch\n", false));
    boostMachine();
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe("Couldn't move the build to your server. Nothing was charged. Deploy again.")
        ->and(BuildMachine::withoutTeamScope()->sole()->outcome)->toBe(BuildMachineOutcome::TransferFailed);
});

it('marks machine_lost when the build machine connection drops', function () {
    boostServer();
    boostMachine()->loseConnection('/run build/');
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe(BuildMachineLost::MESSAGE)
        ->and(BuildMachine::withoutTeamScope()->sole()->outcome)->toBe(BuildMachineOutcome::MachineLost)
        ->and(app(FakeProvider::class)->serverCount())->toBe(0);
});

it('marks timed_out when the build runs past 45 minutes', function () {
    boostServer();
    boostMachine()->respondTo('/run build/', new CommandResult(-1, '', true));
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->failure_reason)->toBe('The build took more than 45 minutes on the boost machine.')
        ->and(BuildMachine::withoutTeamScope()->sole()->outcome)->toBe(BuildMachineOutcome::TimedOut);
});

it('marks cancelled when cancel is requested during install', function () {
    boostServer();
    $deploymentId = null;
    boostMachine()->respondTo('/frozen-lockfile/', function () use (&$deploymentId) {
        Deployment::withoutTeamScope()->whereKey($deploymentId)->update(['cancel_requested_at' => now()]);

        return new CommandResult(0, '', false);
    });
    $app = boostedApp();
    Deployment::created(function (Deployment $d) use (&$deploymentId) {
        $deploymentId = $d->id;
    });

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($machine->outcome)->toBe(BuildMachineOutcome::Cancelled)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed);
});

it('fails with the eligibility reason instead of building on the server', function () {
    $server = boostServer(arch: 'aarch64');
    boostMachine();
    $app = boostedApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("Build boost isn't available for ARM servers yet.")
        ->and(BuildMachine::withoutTeamScope()->count())->toBe(0)
        ->and(collect($server->scripts)->pluck('script')->contains(fn (string $s) => str_contains($s, 'pnpm install')))->toBeFalse();
});

it('pins the server pnpm version on the machine when package.json has no packageManager', function () {
    boostServer();
    $machineShell = boostMachine();

    app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    $machineShell->assertRanScriptContaining("corepack prepare 'pnpm@9.12.0' --activate");
});

it('does not boost a rollback', function () {
    boostServer();
    boostMachine();
    $app = boostedApp();
    $previous = Deployment::factory()->for($app, 'application')->create(['status' => DeploymentStatus::Completed, 'release_path' => $app->path().'/releases/old']);

    $deployment = app(QueueDeployment::class)->handle($app, 'rollback', rollbackOf: $previous);

    expect($deployment->fresh()->build_boost)->toBeNull()
        ->and(BuildMachine::withoutTeamScope()->count())->toBe(0);
});

it('queues a deploy with the app setting unless a size is passed', function () {
    boostServer();
    boostMachine();
    $app = boostedApp(null);

    $plain = app(QueueDeployment::class)->handle($app, 'manual');
    $boosted = app(QueueDeployment::class)->handle($app, 'redeploy', boost: BoostSize::Gb16);

    expect($plain->fresh()->build_boost)->toBeNull()
        ->and($boosted->fresh()->build_boost)->toBe(BoostSize::Gb16)
        ->and($app->fresh()->build_boost)->toBeNull();
});

/* ---------------------------------------------------------- final review fixes */

it('deletes the build machine before the server downloads the build, then bills it', function () {
    boostServer();
    boostMachine();

    $deployment = app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    $out = (string) $deployment->stages()->where('stage', 'building')->value('output');
    expect(strpos($out, 'Build machine: deleted.'))->toBeInt()
        ->and(strpos($out, 'Build machine: deleted.'))->toBeLessThan((int) strpos($out, 'Moving the build to'))
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(1);
});

it('signs the download link after packing, so a slow upload does not expire it', function () {
    Date::setTestNow('2026-12-09 10:00:00');
    FakeBuildMachineShell::install()->respondTo('/tar -czf/', function () {
        Date::setTestNow(now()->addMinutes(20));

        return new CommandResult(0, '::sha256:: '.BOOST_SHA."\n", false);
    });
    $server = boostServer();

    app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    $server->assertRanScriptContaining('X-Amz-Date=20261209T102');
});

it('caps the pack step at the time the machine has left', function () {
    boostServer();
    $machine = FakeBuildMachineShell::install()
        ->respondTo('/run build/', function () {
            Date::setTestNow(now()->addMinutes(40));

            return new CommandResult(0, '', false);
        })
        ->respondTo('/tar -czf/', new CommandResult(0, '::sha256:: '.BOOST_SHA."\n", false));

    app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    $pack = collect($machine->scripts)->search(fn (string $s) => str_contains($s, 'tar -czf'));
    expect($machine->timeouts[$pack])->toBeLessThanOrEqual(5 * 60 + 5);
});

it('charges nothing when the build machine cannot clone', function () {
    boostServer();
    boostMachine()->respondTo('/git clone --depth 50/', new CommandResult(128, "fatal: unable to access\n", false));

    $deployment = app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toContain('Nothing was charged')
        ->and(BuildMachine::withoutTeamScope()->sole()->outcome)->toBe(BuildMachineOutcome::SetupFailed)
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(0);
});

it('charges nothing when cancelled while waiting for a free machine', function () {
    boostServer();
    boostMachine();
    $app = boostedApp();
    app(PlatformSettings::class)->set(PlatformSettingKey::BuildBoostTeamLimit, 1, User::factory()->create());
    BuildMachine::withoutTeamScope()->forceCreate([
        'team_id' => $app->team_id, 'provider_type' => ProviderType::Fake, 'region' => 'fake-1', 'size' => BoostSize::Gb8,
        'status' => BuildMachineStatus::Ready, 'price_units_per_minute' => 1000,
    ]);
    Sleep::whenFakingSleep(function () {
        Deployment::withoutTeamScope()->where('status', DeploymentStatus::Installing)->update(['cancel_requested_at' => now()]);
    });

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and(BuildMachine::withoutTeamScope()->where('deployment_id', $deployment->id)->count())->toBe(0)
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(0);
});

it('charges nothing when cancelled before the machine is ready', function () {
    boostServer();
    boostMachine()->ready = false;
    Sleep::whenFakingSleep(function () {
        if (BuildMachine::withoutTeamScope()->where('status', BuildMachineStatus::Creating)->exists()) {
            Deployment::withoutTeamScope()->update(['cancel_requested_at' => now()]);
        }
    });

    $deployment = app(QueueDeployment::class)->handle(boostedApp(), 'manual');

    $machine = BuildMachine::withoutTeamScope()->sole();
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($machine->outcome)->toBe(BuildMachineOutcome::CancelledEarly)
        ->and($machine->status)->toBe(BuildMachineStatus::Destroyed)
        ->and(UsageRecord::withoutTeamScope()->where('kind', UsageRecord::BUILD_BOOST)->count())->toBe(0);
});

it('masks env values added during the deploy in later output', function () {
    boostServer();
    $app = boostedApp();
    boostMachine()
        ->respondTo('/git clone --depth 50/', function () use ($app) {
            $app->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 'fresh-db-password-123']);

            return new CommandResult(0, '', false);
        })
        ->respondTo('/run build/', new CommandResult(0, "connecting with fresh-db-password-123\n", false));

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $out = (string) $deployment->stages()->where('stage', 'building')->value('output');
    expect($out)->toContain('connecting with')->not->toContain('fresh-db-password-123');
});
