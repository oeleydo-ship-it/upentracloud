<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\StageRunner;
use App\Domains\Deployments\Pipeline\Stages\BuildStage;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

function laravelServer(): FakeSshService
{
    return FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: 3f2a9c1d\n::message:: Ship it\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

function laravelApp(array $attributes = []): Application
{
    return Application::factory()->type(AppType::Laravel)->create($attributes);
}

function appOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

it('deploys a laravel app through every stage', function () {
    $ssh = laravelServer();
    $app = laravelApp();
    $app->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 's3cr3t-value']);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual', appOwner($app));

    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::Completed)
        ->and($deployment->failure_reason)->toBeNull()
        ->and($deployment->commit_sha)->toBe('3f2a9c1d')
        ->and($deployment->commit_message)->toBe('Ship it')
        ->and($deployment->release_path)->toBe($app->path().'/releases/'.$deployment->ulid)
        ->and($deployment->stages()->pluck('status', 'stage')->map->value->all())
        ->toBe(['cloning' => 'done', 'installing' => 'done', 'building' => 'done', 'deploying' => 'done', 'testing' => 'done']);
    $ssh->assertRanScriptContaining('install -o upentra -g upentra -m 600');
    $ssh->assertRanScriptContaining('composer install --no-dev --optimize-autoloader --no-interaction');
    $ssh->assertRanScriptContaining('php artisan migrate --force');
    expect($ssh->files["/root/.upentra/uploads/{$deployment->ulid}.env"])->toContain('DB_PASSWORD="s3cr3t-value"')
        ->and($ssh->files["/root/.upentra/uploads/{$deployment->ulid}.key"])->toBe('test-private-key');
});

it('never puts env values or the deploy key in scripts or stage output', function () {
    $ssh = laravelServer();
    $app = laravelApp();
    $app->production()->variables()->create(['key' => 'DB_PASSWORD', 'value' => 's3cr3t-value']);

    app(QueueDeployment::class)->handle($app, 'manual', appOwner($app));

    $everything = collect($ssh->scripts)->pluck('script')->implode("\n").DeploymentStage::query()->pluck('output')->implode("\n");
    expect($everything)->not->toContain('s3cr3t-value')->not->toContain('test-private-key');
});

it('cancels older queued deploys when a newer one is queued', function () {
    Queue::fake();
    $app = laravelApp();

    $first = app(QueueDeployment::class)->handle($app, 'push');
    $second = app(QueueDeployment::class)->handle($app, 'push');

    expect($first->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($second->fresh()->status)->toBe(DeploymentStatus::Queued)
        ->and($second->stages()->count())->toBe(5);
    Queue::assertPushed(RunDeployment::class, 2);
    Queue::assertPushed(RunDeployment::class, fn (RunDeployment $job) => $job->connection === config('queue.long_connection') && $job->queue === 'deployments');
});

it('does nothing for a deploy cancelled while it waited', function () {
    Queue::fake();
    $ssh = FakeSshService::install();
    $deployment = app(QueueDeployment::class)->handle(laravelApp(), 'push');
    $deployment->transitionTo(DeploymentStatus::Cancelled);

    app()->call([new RunDeployment($deployment->id), 'handle']);

    expect($ssh->scripts)->toBe([])->and($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled);
});

it('puts the job back on the queue instead of waiting while another deploy of the app runs', function () {
    Queue::fake();
    $ssh = FakeSshService::install();
    $app = laravelApp();
    $deployment = app(QueueDeployment::class)->handle($app, 'manual');
    $lock = Cache::lock("deploy:app:{$app->id}", 60);
    $lock->get();

    $job = (new RunDeployment($deployment->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(delay: RunDeployment::RETRY_SECONDS);
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Queued)
        ->and($ssh->scripts)->toBe([]);
    $lock->release();
});

it('gives up with a clear reason once it has waited too long for the other deploy', function () {
    Queue::fake();
    config(['deployments.lock_wait' => 60]);
    $ssh = FakeSshService::install();
    $app = laravelApp();
    $deployment = app(QueueDeployment::class)->handle($app, 'manual');
    $job = new RunDeployment($deployment->id);
    $lock = Cache::lock("deploy:app:{$app->id}", 600);
    $lock->get();

    $this->travel(61)->seconds();
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe('Another deploy of this app is still running. Deploy again when it finishes.')
        ->and($ssh->scripts)->toBe([]);
    $lock->release();
});

it('retries only for the lock, never after a real exception', function () {
    $job = new RunDeployment(1);

    expect($job->maxExceptions)->toBe(1)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addSeconds((int) config('deployments.lock_wait'))->getTimestamp());
});

it('fails at the stage that failed and keeps the reason', function () {
    laravelServer()->respondTo('/composer install/', new CommandResult(1, "Your lock file is out of date\n", false));
    $app = laravelApp();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toBe('composer install failed. See the Installing output.')
        ->and($deployment->stages()->pluck('status', 'stage')->map->value->all())
        ->toBe(['cloning' => 'done', 'installing' => 'failed', 'building' => 'pending', 'deploying' => 'pending', 'testing' => 'pending']);
});

it('fails fast when the server is not ready', function () {
    $ssh = FakeSshService::install();
    $app = laravelApp();
    Server::withoutTeamScope()->whereKey($app->server_id)->update(['status' => ServerStatus::Failed]);

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("The server isn't ready, so nothing was deployed. Check the server, then deploy again.")
        ->and($ssh->scripts)->toBe([]);
});

it('marks an interrupted deploy failed', function () {
    Queue::fake();
    $deployment = app(QueueDeployment::class)->handle(laravelApp(), 'manual');
    $deployment->transitionTo(DeploymentStatus::Installing);
    $deployment->stages()->where('stage', 'installing')->update(['status' => StageStatus::Running]);

    (new RunDeployment($deployment->id))->failed(new RuntimeException('worker died'));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe('The deploy was interrupted. Deploy again.')
        ->and($deployment->stages()->where('stage', 'installing')->sole()->status)->toBe(StageStatus::Failed);
});

it('lets developers start a deploy and shows its stages', function () {
    Queue::fake();
    $app = laravelApp();
    $developer = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($developer, ['role' => TeamRole::Developer->value]);
    $developer->forceFill(['current_team_id' => $app->team_id])->save();

    $this->actingAs($developer)->post("/apps/{$app->ulid}/deployments")->assertRedirect("/apps/{$app->ulid}");

    $deployment = Deployment::withoutTeamScope()->sole();
    expect($deployment->trigger)->toBe('manual')->and($deployment->triggered_by)->toBe($developer->id);
    $this->actingAs($developer)->getJson("/apps/{$app->ulid}/deployments/{$deployment->ulid}")
        ->assertOk()
        ->assertJsonPath('deployment.ulid', $deployment->ulid)
        ->assertJsonPath('deployment.status', 'queued')
        ->assertJsonCount(5, 'deployment.stages');
});

it('stops viewers and other teams from deploying', function () {
    Queue::fake();
    $app = laravelApp();
    $viewer = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $app->team_id])->save();
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($viewer)->post("/apps/{$app->ulid}/deployments")->assertForbidden();
    $this->actingAs($stranger)->post("/apps/{$app->ulid}/deployments")->assertNotFound();
    expect(Deployment::withoutTeamScope()->count())->toBe(0);
});

it('returns 404 for a deployment of another app', function () {
    Queue::fake();
    $app = laravelApp();
    $other = Application::factory()->create(['server_id' => $app->server_id]);
    $deployment = app(QueueDeployment::class)->handle($other, 'manual');

    $owner = appOwner($app);
    $this->actingAs($owner)->getJson("/apps/{$app->ulid}/deployments/{$deployment->ulid}")->assertNotFound();
    $this->actingAs($owner)->getJson("/apps/{$other->ulid}/deployments/{$deployment->ulid}")->assertOk();
});

it('fails the deploy with a clear reason when something unexpected breaks', function () {
    laravelServer()->respondTo('/composer install/', new CommandResult(0, '', false));
    $app = laravelApp();
    app()->bind(BuildStage::class, fn () => throw new LogicException('boom'));

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("Something went wrong on Upentra's side. Deploy again, and contact support if it keeps happening.");
});

it('stops a running deploy before its next stage once the app is deleted', function () {
    laravelServer();
    $app = laravelApp();
    $deployment = Deployment::factory()->create(['application_id' => $app->id, 'status' => DeploymentStatus::Queued]);
    $context = DeploymentContext::for($deployment);
    $app->delete();

    expect(fn () => app(StageRunner::class)->run($context, app(BuildStage::class)))
        ->toThrow(DeploymentFailed::class, 'The app was deleted.');
    expect($deployment->stages()->count())->toBe(0);
});

it('removes a deleted app from the server only after its running deploy lets go', function () {
    Queue::fake();
    $ssh = FakeSshService::install();
    $app = laravelApp(['slug' => 'shop']);
    $lock = Cache::lock("deploy:app:{$app->id}", 60);
    $lock->get();

    app(DeleteApplication::class)->handle($app, appOwner($app));

    $job = null;
    Queue::assertPushed(RemoveAppFromServer::class, function ($pushed) use (&$job) {
        $job = $pushed;

        return true;
    });
    expect(collect($ssh->scripts)->pluck('script')->implode("\n"))->not->toContain('remove-app');

    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased();
    expect($ssh->scripts)->toBe([]);

    $lock->release();
    $job = unserialize(serialize($job))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertNotReleased();
    expect(collect($ssh->scripts)->pluck('script')->implode("\n"))->toContain("'/home/upentra/apps/shop'");
});
