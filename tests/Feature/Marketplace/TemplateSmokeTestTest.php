<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Jobs\FinishTemplateSmokeTest;
use App\Domains\Marketplace\Jobs\StartTemplateSmokeTest;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateSmokeRun;
use App\Domains\Marketplace\Notifications\TemplateSmokeTestsFailed;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    FakeDns::install();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    onBusinessPlan($this->owner->currentTeam);
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'smoke-box']);
    config(['marketplace.smoke_server' => $this->server->ulid]);
    $this->ghost = Template::factory()->create(['name' => 'Ghost', 'slug' => 'ghost', 'environment_variables' => [],
        'admin_login' => ['setup' => 'first_visit', 'login_path' => '/ghost', 'username' => null, 'password' => null,
            'username_label' => 'Email', 'password_label' => 'Password', 'note' => null]]);
    $this->kuma = Template::factory()->create(['name' => 'Uptime Kuma', 'slug' => 'uptime-kuma', 'environment_variables' => []]);
});

/** Runs Start for these templates and returns the running smoke run. */
function startSmoke(array $ids, string $batch = 'b1'): ?TemplateSmokeRun
{
    app()->call([new StartTemplateSmokeTest($batch, $ids), 'handle']);

    return TemplateSmokeRun::query()->latest('id')->first();
}

function finishSmoke(TemplateSmokeRun $run, array $remaining = []): void
{
    app()->call([new FinishTemplateSmokeTest($run->id, $remaining), 'handle']);
}

function smokeDeployment(TemplateSmokeRun $run): Deployment
{
    return Deployment::withoutTeamScope()->where('application_id', $run->application_id)->sole();
}

it('does nothing without a smoke server', function () {
    config(['marketplace.smoke_server' => null]);

    $this->artisan('upentra:smoke-templates')
        ->expectsOutputToContain("MARKETPLACE_SMOKE_SERVER isn't set; skipping.")
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('refuses a smoke team with limited deploys', function () {
    $other = User::factory()->withPersonalTeam()->create();
    $this->server->forceFill(['team_id' => $other->current_team_id])->save();

    $this->artisan('upentra:smoke-templates')
        ->expectsOutputToContain("The smoke server's team needs a plan with unlimited deploys.")
        ->assertFailed();
});

it('starts a batch over the active templates', function () {
    Template::factory()->create(['name' => 'Retired', 'slug' => 'retired', 'is_active' => false]);

    $this->artisan('upentra:smoke-templates')->assertSuccessful();

    Queue::assertPushed(StartTemplateSmokeTest::class, fn (StartTemplateSmokeTest $job) => $job->templateIds === [$this->ghost->id, $this->kuma->id]);
});

it('removes apps left over from an earlier run', function () {
    Application::factory()->create(['team_id' => $this->server->team_id, 'server_id' => $this->server->id, 'name' => 'smoke-old']);
    $keep = Application::factory()->create(['team_id' => $this->server->team_id, 'server_id' => $this->server->id, 'name' => 'shop']);

    $this->artisan('upentra:smoke-templates')->assertSuccessful();

    expect(Application::withoutTeamScope()->pluck('name')->all())->toBe(['shop'])
        ->and($keep->fresh())->not->toBeNull();
});

it('installs the template and waits for its deploy', function () {
    $run = startSmoke([$this->ghost->id, $this->kuma->id]);

    expect($run->status)->toBe('running')
        ->and(Application::withoutTeamScope()->find($run->application_id)->name)->toBe('smoke-ghost');
    Queue::assertPushed(FinishTemplateSmokeTest::class, fn (FinishTemplateSmokeTest $job) => $job->runId === $run->id && $job->remaining === [$this->kuma->id]);
});

it('keeps waiting while the deploy runs', function () {
    $run = startSmoke([$this->ghost->id]);
    $run->forceFill(['started_at' => now()->subMinutes(65)])->save();
    smokeDeployment($run)->forceFill(['started_at' => now()->subMinutes(35)])->save();
    Queue::fake();

    finishSmoke($run);

    expect($run->fresh()->status)->toBe('running')
        ->and(Application::withoutTeamScope()->find($run->application_id))->not->toBeNull();
    Queue::assertPushed(FinishTemplateSmokeTest::class);
});

it('passes when the deploy completes and the sign-in page answers', function () {
    $run = startSmoke([$this->ghost->id, $this->kuma->id]);
    smokeDeployment($run)->forceFill(['status' => DeploymentStatus::Completed])->save();
    $this->ssh->respondTo('#curl .*/ghost#', new CommandResult(0, '200', false));
    Queue::fake();

    finishSmoke($run, [$this->kuma->id]);

    expect($run->fresh()->status)->toBe('passed')
        ->and(Application::withoutTeamScope()->where('name', 'smoke-ghost')->exists())->toBeFalse();
    Queue::assertPushed(StartTemplateSmokeTest::class, fn (StartTemplateSmokeTest $job) => $job->templateIds === [$this->kuma->id]);
});

it('fails when the sign-in page errors', function () {
    $run = startSmoke([$this->ghost->id]);
    smokeDeployment($run)->forceFill(['status' => DeploymentStatus::Completed])->save();
    $this->ssh->respondTo('#curl #', new CommandResult(0, '502', false));

    finishSmoke($run);

    expect($run->fresh()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'The sign-in page answered 502.']);
});

it('fails when the deploy fails', function () {
    $run = startSmoke([$this->ghost->id]);
    smokeDeployment($run)->forceFill(['status' => DeploymentStatus::Failed, 'failure_reason' => 'Image not found.'])->save();

    finishSmoke($run);

    expect($run->fresh()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'Image not found.'])
        ->and(Application::withoutTeamScope()->where('name', 'smoke-ghost')->exists())->toBeFalse();
});

it('fails the run when the smoke server isn\'t ready', function () {
    Notification::fake();
    $this->server->forceFill(['status' => ServerStatus::Offline])->save();

    $run = startSmoke([$this->ghost->id, $this->kuma->id]);

    expect($run->only('status', 'message'))->toBe(['status' => 'failed', 'message' => "The smoke server isn't ready."])
        ->and(Application::withoutTeamScope()->exists())->toBeFalse()
        ->and(TemplateSmokeRun::query()->count())->toBe(1);
    Queue::assertNotPushed(StartTemplateSmokeTest::class);
});

it('mails super admins once when the batch had failures', function () {
    Notification::fake();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $run = startSmoke([$this->ghost->id]);
    smokeDeployment($run)->forceFill(['status' => DeploymentStatus::Failed, 'failure_reason' => 'Image not found.'])->save();

    finishSmoke($run);

    Notification::assertSentTo($admin, TemplateSmokeTestsFailed::class, fn (TemplateSmokeTestsFailed $n) => $n->failures === ['Ghost: Image not found.'] && str_ends_with($n->url, '/admin/templates'));
    Notification::assertNotSentTo($this->owner, TemplateSmokeTestsFailed::class);
});

it('sends nothing when every template passed', function () {
    Notification::fake();
    User::factory()->withPersonalTeam()->superAdmin()->create();
    $run = startSmoke([$this->ghost->id]);
    smokeDeployment($run)->forceFill(['status' => DeploymentStatus::Completed])->save();
    $this->ssh->respondTo('#curl #', new CommandResult(0, '302', false));

    finishSmoke($run);

    Notification::assertNothingSent();
});

it("shows each template's last smoke result on Admin → Templates", function () {
    $this->freezeTime();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    TemplateSmokeRun::query()->create(['batch' => 'old', 'template_id' => $this->ghost->id, 'status' => 'passed', 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2)]);
    TemplateSmokeRun::query()->create(['batch' => 'new', 'template_id' => $this->ghost->id, 'status' => 'failed', 'message' => 'Image not found.', 'started_at' => now()->subDay(), 'finished_at' => now()->subDay()]);
    TemplateSmokeRun::query()->create(['batch' => 'now', 'template_id' => $this->ghost->id, 'status' => 'running', 'started_at' => now()]);

    $this->actingAs($admin)->get('/admin/templates')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('templates.0.name', 'Ghost')
            ->where('templates.0.smoke.status', 'failed')
            ->where('templates.0.smoke.message', 'Image not found.')
            ->where('templates.0.smoke.finishedAt', now()->subDay()->toIso8601String())
            ->where('templates.1.smoke', null));
});

it('won\'t start while another batch is running', function () {
    TemplateSmokeRun::query()->create(['batch' => 'live', 'template_id' => $this->ghost->id, 'status' => 'running', 'started_at' => now()->subMinutes(20)]);
    $live = Application::factory()->create(['team_id' => $this->server->team_id, 'server_id' => $this->server->id, 'name' => 'smoke-ghost']);

    $this->artisan('upentra:smoke-templates')
        ->expectsOutputToContain('A smoke test is already running')
        ->assertSuccessful();

    expect($live->fresh())->not->toBeNull();
    Queue::assertNotPushed(StartTemplateSmokeTest::class);
});

it('closes runs stuck for hours before starting', function () {
    $stuck = TemplateSmokeRun::query()->create(['batch' => 'dead', 'template_id' => $this->ghost->id, 'status' => 'running', 'started_at' => now()->subHours(4)]);

    $this->artisan('upentra:smoke-templates')->assertSuccessful();

    expect($stuck->fresh()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'The check stopped without finishing.']);
    Queue::assertPushed(StartTemplateSmokeTest::class);
});

it('fails the run and moves on when a finish job dies', function () {
    $run = startSmoke([$this->ghost->id, $this->kuma->id]);
    Queue::fake();

    (new FinishTemplateSmokeTest($run->id, [$this->kuma->id]))->failed(new RuntimeException('worker killed'));

    expect($run->fresh()->status)->toBe('failed')
        ->and(Application::withoutTeamScope()->where('name', 'smoke-ghost')->exists())->toBeFalse();
    Queue::assertPushed(StartTemplateSmokeTest::class, fn (StartTemplateSmokeTest $job) => $job->templateIds === [$this->kuma->id]);
});

it('fails the run and moves on when a start job dies', function () {
    $run = TemplateSmokeRun::query()->create(['batch' => 'b1', 'template_id' => $this->ghost->id, 'status' => 'running', 'started_at' => now()]);

    (new StartTemplateSmokeTest('b1', [$this->ghost->id, $this->kuma->id]))->failed(new RuntimeException('worker killed'));

    expect($run->fresh()->status)->toBe('failed');
    Queue::assertPushed(StartTemplateSmokeTest::class, fn (StartTemplateSmokeTest $job) => $job->templateIds === [$this->kuma->id]);
});

it('runs the smoke jobs on the long queue connection', function () {
    expect((new StartTemplateSmokeTest('b', [1]))->connection)->toBe(config('queue.long_connection'))
        ->and((new FinishTemplateSmokeTest(1, []))->connection)->toBe(config('queue.long_connection'));
});
