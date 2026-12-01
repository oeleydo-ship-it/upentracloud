<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Events\DeploymentStageChanged;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function centerServer(): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: 3f2a9c1d\n::message:: Ship it\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

function centerOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

function deploymentOf(Application $app, DeploymentStatus $status, array $attributes = []): Deployment
{
    return Deployment::factory()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'status' => $status, ...$attributes]);
}

/* ------------------------------------------------------------------ cancel */

it('cancels a queued deployment at once', function () {
    Queue::fake();
    $app = Application::factory()->type(AppType::Laravel)->create();
    $owner = centerOwner($app);
    $deployment = deploymentOf($app, DeploymentStatus::Queued);

    $this->actingAs($owner)->post(route('apps.deployments.cancel', [$app->ulid, $deployment->ulid]))->assertSessionHasNoErrors();

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Cancelled)->cancelled_by->toBe($owner->id);
});

it('stops a running deployment before traffic switches and leaves the live release alone', function () {
    $ssh = centerServer();
    $app = Application::factory()->type(AppType::Laravel)->create();
    $owner = centerOwner($app);

    // Ask to cancel while "installing" runs, as a user clicking Cancel would.
    Event::listen(DeploymentStageChanged::class, function (DeploymentStageChanged $e) use ($owner): void {
        if ($e->stage === 'installing' && $e->status === 'running') {
            Deployment::withoutTeamScope()->where('ulid', $e->deploymentUlid)->update(['cancel_requested_at' => now(), 'cancelled_by' => $owner->id]);
        }
    });

    $deployment = app(QueueDeployment::class)->handle($app, 'manual', $owner)->fresh();

    expect($deployment->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->stages()->pluck('status', 'stage')->map->value->all())
        ->toBe(['cloning' => 'done', 'installing' => 'done', 'building' => 'skipped', 'deploying' => 'skipped', 'testing' => 'skipped']);
    // Never activated: the app keeps its old active colour.
    expect($app->fresh()->active_color)->toBe($app->active_color);
});

it('refuses to cancel once traffic is switching or the deployment finished', function (DeploymentStatus $status, string $message) {
    $app = Application::factory()->type(AppType::Laravel)->create();
    $deployment = deploymentOf($app, $status);

    $this->actingAs(centerOwner($app))->post(route('apps.deployments.cancel', [$app->ulid, $deployment->ulid]))
        ->assertSessionHasErrors(['deployment' => $message]);
    expect($deployment->fresh()->cancel_requested_at)->toBeNull();
})->with([
    [DeploymentStatus::Deploying, 'Too late to cancel: traffic is switching to the new release. Roll back afterwards if needed.'],
    [DeploymentStatus::Completed, 'This deployment already finished.'],
]);

it('records a cancel request for a building deployment and lets viewers do nothing', function () {
    $app = Application::factory()->type(AppType::Laravel)->create();
    $deployment = deploymentOf($app, DeploymentStatus::Building);
    $viewer = User::factory()->create();
    Team::query()->findOrFail($app->team_id)->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $app->team_id])->save();

    $this->actingAs($viewer)->post(route('apps.deployments.cancel', [$app->ulid, $deployment->ulid]))->assertForbidden();
    $this->actingAs(centerOwner($app))->post(route('apps.deployments.cancel', [$app->ulid, $deployment->ulid]))->assertSessionHasNoErrors();

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Building)->cancel_requested_at->not->toBeNull();
});

/* --------------------------------------------------------------------- log */

it('downloads the whole log as text, for team members only', function () {
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'blog']);
    $deployment = deploymentOf($app, DeploymentStatus::Failed, ['failure_reason' => 'npm exploded']);
    DeploymentStage::query()->create(['deployment_id' => $deployment->id, 'stage' => 'cloning', 'status' => StageStatus::Done, 'output' => "Cloning into release\n"]);
    DeploymentStage::query()->create(['deployment_id' => $deployment->id, 'stage' => 'building', 'status' => StageStatus::Failed, 'output' => "npm ERR! boom\n"]);

    $response = $this->actingAs(centerOwner($app))->get(route('apps.deployments.log', [$app->ulid, $deployment->ulid]))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename="blog-'.$deployment->ulid.'.log"')
        ->and($response->getContent())->toContain('Failure: npm exploded')
        ->toContain('===== Cloning (done) =====')
        ->toContain('npm ERR! boom');

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->get(route('apps.deployments.log', [$app->ulid, $deployment->ulid]))->assertNotFound();
});

/* ------------------------------------------------------------------ center */

it('lists the team\'s deployments with stats, filters and durations', function () {
    Date::setTestNow('2026-11-30 12:00:00');
    $app = Application::factory()->type(AppType::Laravel)->create(['name' => 'shop']);
    $other = Application::factory()->type(AppType::Laravel)->create(['team_id' => $app->team_id, 'server_id' => $app->server_id, 'name' => 'blog']);
    deploymentOf($app, DeploymentStatus::Completed, ['started_at' => '2026-11-30 11:00:00', 'finished_at' => '2026-11-30 11:02:00', 'commit_message' => 'Fix checkout']);
    deploymentOf($app, DeploymentStatus::Completed, ['started_at' => '2026-11-29 11:00:00', 'finished_at' => '2026-11-29 11:04:00']);
    deploymentOf($app, DeploymentStatus::Failed);
    deploymentOf($other, DeploymentStatus::Building, ['started_at' => '2026-11-30 11:59:00']);
    deploymentOf($other, DeploymentStatus::Cancelled);

    $stranger = Application::factory()->type(AppType::Laravel)->create();
    deploymentOf($stranger, DeploymentStatus::Failed);

    $owner = centerOwner($app);

    $this->actingAs($owner)->get(route('deployments.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('deployments/index')
            ->has('deployments.data', 5)
            ->where('stats.total', 5)
            ->where('stats.succeeded', 2)
            ->where('stats.failed', 1)
            ->where('stats.cancelled', 1)
            ->where('stats.inProgress', 1)
            ->where('stats.successRate', 66.7)
            ->where('stats.avgDurationSeconds', 180)
            ->where('stats.maxDurationSeconds', 240)
            ->has('stats.daily', 14)
            ->where('deployments.data.1.durationSeconds', 60) // running: measured until now
            ->where('deployments.data.1.canCancel', true)
            ->where('canDeploy', true));

    $this->actingAs($owner)->get(route('deployments.index', ['outcome' => 'succeeded', 'app' => $app->ulid, 'q' => 'checkout']))
        ->assertInertia(fn (Assert $page) => $page->has('deployments.data', 1)->where('deployments.data.0.commitMessage', 'Fix checkout'));

    $this->actingAs($owner)->get(route('deployments.index', ['outcome' => 'in_progress']))
        ->assertInertia(fn (Assert $page) => $page->has('deployments.data', 1)->where('deployments.data.0.app.name', 'blog'));

    $this->actingAs($owner)->get(route('deployments.index', ['outcome' => 'bogus']))->assertSessionHasErrors('outcome');
});

it('can redeploy from the center and stay there', function () {
    Queue::fake();
    $app = Application::factory()->type(AppType::Laravel)->create();
    $deployment = deploymentOf($app, DeploymentStatus::Completed, ['commit_sha' => 'abc1234']);

    $this->actingAs(centerOwner($app))->from(route('deployments.index'))
        ->post(route('apps.deployments.redeploy', [$app->ulid, $deployment->ulid]), ['stay' => true])
        ->assertRedirect(route('deployments.index'));

    Queue::assertPushed(RunDeployment::class);
});
