<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    confirmedIdentity();
    FakeDns::install();
    FakeSshService::install();
    Queue::fake();
});

const MODE_SHA = '3f2a9c1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39';

function modePush(Application $app, array $overrides = []): TestResponse
{
    $body = json_encode([
        'ref' => 'refs/heads/main',
        'after' => MODE_SHA,
        'deleted' => false,
        'head_commit' => ['message' => "Fix cart totals\n\nLonger description"],
        ...$overrides,
    ]);

    return test()->call('POST', "/webhooks/github/{$app->ulid}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $app->webhook_secret),
        'HTTP_X_GITHUB_DELIVERY' => (string) Str::uuid(),
    ], $body);
}

function modeOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

it('makes new git apps manual-deploy by default', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::query()->findOrFail($owner->current_team_id);
    $server = Server::factory()->ready()->create(['team_id' => $team->id]);

    $app = app(CreateApplication::class)->handle($team, $owner, [
        'name' => 'shop', 'server' => $server->ulid, 'type' => 'static', 'branch' => 'main', 'repository_url' => 'https://github.com/acme/shop.git',
    ]);

    expect($app->fresh()->auto_deploy)->toBeFalse();
});

it('keeps existing apps on automatic deploys', function () {
    $app = Application::factory()->create();

    expect($app->fresh()->auto_deploy)->toBeTrue();
});

it('records a push without deploying in manual mode', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => false]);

    modePush($app)->assertStatus(202)->assertJson(['status' => 'recorded']);

    $app->refresh();
    expect(Deployment::withoutTeamScope()->exists())->toBeFalse()
        ->and($app->pending_commit_sha)->toBe(MODE_SHA)
        ->and($app->pending_commit_message)->toBe('Fix cart totals')
        ->and($app->pending_commit_at)->not->toBeNull();
});

it('records nothing in manual mode for pushes to another branch', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => false]);

    modePush($app, ['ref' => 'refs/heads/dev'])->assertStatus(202)->assertJson(['status' => 'ignored']);

    expect($app->fresh()->pending_commit_sha)->toBeNull();
});

it('deploys a push in automatic mode', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => true]);

    modePush($app)->assertStatus(202)->assertJson(['status' => 'queued']);

    expect(Deployment::withoutTeamScope()->sole()->trigger)->toBe('push')
        ->and($app->fresh()->pending_commit_sha)->toBeNull();
});

it('clears the waiting commit once the branch is deployed', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => false]);
    modePush($app);

    app(QueueDeployment::class)->handle($app->fresh(), 'manual', modeOwner($app));

    expect($app->fresh()->pending_commit_sha)->toBeNull();
});

it('keeps the waiting commit when an older commit is redeployed', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => false]);
    modePush($app);

    app(QueueDeployment::class)->handle($app->fresh(), 'redeploy', modeOwner($app), str_repeat('a', 40), 'old');

    expect($app->fresh()->pending_commit_sha)->toBe(MODE_SHA);
});

it('saves the deploy mode from settings', function () {
    $app = Application::factory()->create(['auto_deploy' => true]);

    $this->actingAs(modeOwner($app))->patch("/apps/{$app->ulid}", [
        'branch' => 'main', 'auto_deploy' => false, 'type' => $app->type->value,
    ])->assertRedirect();

    expect($app->fresh()->auto_deploy)->toBeFalse();
});

it('shows the waiting commit on the app page', function () {
    $app = Application::factory()->create(['branch' => 'main', 'auto_deploy' => false]);
    modePush($app);

    $this->actingAs(modeOwner($app))->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.autoDeploy', false)
        ->where('app.pendingCommit.sha', MODE_SHA)
        ->where('app.pendingCommit.shortSha', '3f2a9c1')
        ->where('app.pendingCommit.message', 'Fix cart totals'));
});
