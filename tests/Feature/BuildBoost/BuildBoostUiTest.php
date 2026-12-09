<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\BoostedBuild;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function boostOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

function failedDeploy(Application $app, string $reason, ?BoostSize $boost = null): Deployment
{
    return Deployment::factory()->create([
        'team_id' => $app->team_id, 'application_id' => $app->id, 'status' => DeploymentStatus::Failed,
        'failure_reason' => $reason, 'build_boost' => $boost, 'commit_sha' => 'abc1234',
    ]);
}

beforeEach(fn () => enableBuildBoost());

it('saves the app Build boost setting and refuses unknown sizes', function () {
    $app = boostableApp();
    $owner = boostOwner($app);
    $base = ['branch' => 'main', 'auto_deploy' => true, 'type' => $app->type->value];

    $this->actingAs($owner)->patch(route('apps.update', $app), [...$base, 'build_boost' => '16gb'])->assertSessionHasNoErrors();
    expect($app->fresh()->build_boost)->toBe(BoostSize::Gb16);

    $this->actingAs($owner)->patch(route('apps.update', $app), [...$base, 'build_boost' => '32gb'])->assertSessionHasErrors('build_boost');
    $this->actingAs($owner)->patch(route('apps.update', $app), [...$base, 'build_boost' => null])->assertSessionHasNoErrors();
    expect($app->fresh()->build_boost)->toBeNull();
});

it('shows the prices and why boost is unavailable on the app page', function () {
    $app = boostableApp(planHasBoost: false);

    $this->actingAs(boostOwner($app))->get(route('apps.show', $app))->assertInertia(fn (Assert $page) => $page
        ->where('buildBoost.setting', null)
        ->where('buildBoost.sizes.0.value', '8gb')
        ->where('buildBoost.sizes.0.price', '0.01')
        ->where('buildBoost.sizes.1.price', '0.02')
        ->where('buildBoost.sizes.0.reason', 'Not included in your plan')
        ->etc());
});

it('redeploys once on a build machine without changing the app setting', function () {
    Queue::fake();
    $app = boostableApp();
    $failed = failedDeploy($app, 'The build failed. '.DeploymentContext::OUT_OF_MEMORY.' (the process was killed).');

    $this->actingAs(boostOwner($app))->post(route('apps.deployments.redeploy', [$app->ulid, $failed->ulid]), ['boost' => '8gb'])
        ->assertSessionHasNoErrors();

    expect(Deployment::query()->where('application_id', $app->id)->latest('id')->first()->build_boost)->toBe(BoostSize::Gb8)
        ->and($app->fresh()->build_boost)->toBeNull();
    Queue::assertPushed(RunDeployment::class);
});

it('refuses a boosted redeploy on an ARM server with the reason', function () {
    Queue::fake();
    $app = boostableApp();
    $app->server->forceFill(['arch' => 'aarch64'])->save();
    $failed = failedDeploy($app, 'The build failed.');

    $this->actingAs(boostOwner($app))->post(route('apps.deployments.redeploy', [$app->ulid, $failed->ulid]), ['boost' => '8gb'])
        ->assertSessionHasErrors(['boost' => "Build boost isn't available for ARM servers yet."]);

    Queue::assertNothingPushed();
});

it('offers the next size up after running out of memory', function (?BoostSize $boost, string $reason, ?array $retry) {
    $app = boostableApp();
    failedDeploy($app, $reason, $boost);

    $this->actingAs(boostOwner($app))->get(route('apps.show', $app))->assertInertia(fn (Assert $page) => $page
        ->where('deployments.0.boostRetry', $retry)
        ->etc());
})->with([
    'server ran out' => [null, 'The build failed. '.DeploymentContext::OUT_OF_MEMORY.' (the process was killed).', ['size' => '8gb', 'estimate' => '$0.05', 'reason' => null]],
    '8 GB ran out' => [BoostSize::Gb8, 'The build failed. The 8 GB '.BoostedBuild::OUT_OF_MEMORY.' (the process was killed). Try Build boost 16 GB.', ['size' => '16gb', 'estimate' => '$0.10', 'reason' => null]],
    '16 GB ran out' => [BoostSize::Gb16, 'The build failed. The 16 GB '.BoostedBuild::OUT_OF_MEMORY.' (the process was killed).', null],
    'type error' => [null, 'The build failed. See the Building output.', null],
]);

it('shows the build machine size, minutes and cost on a boosted deploy', function () {
    $app = boostableApp();
    $deployment = Deployment::factory()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'status' => DeploymentStatus::Completed, 'build_boost' => BoostSize::Gb8]);
    BuildMachine::withoutTeamScope()->forceCreate([
        'team_id' => $app->team_id, 'deployment_id' => $deployment->id, 'provider_type' => ProviderType::Fake, 'region' => 'fake-1',
        'size' => BoostSize::Gb8, 'status' => BuildMachineStatus::Destroyed, 'outcome' => BuildMachineOutcome::Succeeded,
        'price_units_per_minute' => 1000, 'created_at' => now()->subMinutes(6), 'destroyed_at' => now(),
    ]);

    $this->actingAs(boostOwner($app))->get(route('apps.show', $app))->assertInertia(fn (Assert $page) => $page
        ->where('deployments.0.buildBoost', ['size' => '8 GB', 'minutes' => 6, 'cost' => '$0.06', 'outcome' => 'succeeded'])
        ->etc());
});

it('shows Build boost minutes on the billing page', function () {
    $app = boostableApp();

    $this->actingAs(boostOwner($app))->get("/teams/{$app->team->ulid}/billing")->assertInertia(fn (Assert $page) => $page
        ->where('usage.boostMinutes', 0)
        ->has('usage.boostFreeLeft')
        ->etc());
});

it('says why a boost retry is not possible instead of offering a button that errors', function () {
    $app = boostableApp(planHasBoost: false);
    failedDeploy($app, 'The build failed. '.DeploymentContext::OUT_OF_MEMORY.' (the process was killed).');

    $this->actingAs(boostOwner($app))->get(route('apps.show', $app))->assertInertia(fn (Assert $page) => $page
        ->where('deployments.0.boostRetry.reason', 'Not included in your plan')
        ->etc());
});

it('refuses to turn Build boost on for an app that cannot use it', function () {
    $app = boostableApp(planHasBoost: false);

    $this->actingAs(boostOwner($app))->put(route('apps.build-boost.update', $app), ['build_boost' => '8gb'])
        ->assertSessionHasErrors(['build_boost' => 'Not included in your plan']);
    $this->actingAs(boostOwner($app))->patch(route('apps.update', $app), ['branch' => 'main', 'auto_deploy' => true, 'type' => $app->type->value, 'build_boost' => '8gb'])
        ->assertSessionHasErrors(['build_boost' => 'Not included in your plan']);

    expect($app->fresh()->build_boost)->toBeNull();
});

it('turns Build boost on from the retry panel without touching other settings', function () {
    $app = boostableApp();
    $app->forceFill(['branch' => 'release'])->save();

    $this->actingAs(boostOwner($app))->put(route('apps.build-boost.update', $app), ['build_boost' => '16gb'])->assertSessionHasNoErrors();

    expect($app->fresh()->build_boost)->toBe(BoostSize::Gb16)->and($app->fresh()->branch)->toBe('release');

    $this->actingAs(boostOwner($app))->put(route('apps.build-boost.update', $app), ['build_boost' => null])->assertSessionHasNoErrors();
    expect($app->fresh()->build_boost)->toBeNull();
});
