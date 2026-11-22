<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Channels\ApplicationChannel;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use App\Domains\Deployments\Events\DeploymentOutput;
use App\Domains\Deployments\Events\DeploymentStageChanged;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Deployments\Pipeline\StageRunner;
use App\Domains\Deployments\Pipeline\Stages\CloneStage;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Event;

function runnerContext(AppType $type = AppType::Laravel): DeploymentContext
{
    $app = Application::factory()->type($type)->create();
    $deployment = Deployment::factory()->create(['application_id' => $app->id]);

    return DeploymentContext::for($deployment);
}

function scriptStage(DeploymentStatus $name, string $script, array $data = [], ?Closure $applies = null): PipelineStage
{
    return new class($name, $script, $data, $applies) implements PipelineStage
    {
        public function __construct(private DeploymentStatus $stageName, private string $script, private array $data, private ?Closure $applies) {}

        public function name(): DeploymentStatus
        {
            return $this->stageName;
        }

        public function appliesTo(AppType $type): bool
        {
            return $this->applies === null || ($this->applies)($type);
        }

        public function run(DeploymentContext $context): void
        {
            $context->run($this->script, $this->data, failure: 'The step failed.');
        }
    };
}

it('runs a stage, records its output and status, and broadcasts both', function () {
    Event::fake([DeploymentOutput::class, DeploymentStageChanged::class]);
    FakeSshService::install()->respondTo('/./', new CommandResult(0, "Cloning into release...\n", false));
    $context = runnerContext();

    app(StageRunner::class)->run($context, scriptStage(DeploymentStatus::Cloning, 'deploy.detect', ['release' => '/tmp/r']));

    $stage = $context->deployment->stages()->where('stage', 'cloning')->sole();
    expect($stage->status)->toBe(StageStatus::Done)
        ->and($stage->output)->toContain('Cloning into release')
        ->and($stage->started_at)->not->toBeNull()
        ->and($stage->finished_at)->not->toBeNull()
        ->and($context->deployment->fresh()->status)->toBe(DeploymentStatus::Cloning);
    Event::assertDispatched(DeploymentOutput::class, fn ($e) => $e->appUlid === $context->app->ulid && str_contains($e->chunk, 'Cloning'));
    Event::assertDispatched(DeploymentStageChanged::class, fn ($e) => $e->stage === 'cloning' && $e->status === 'done');
    expect((new DeploymentOutput($context->app->ulid, $context->deployment->ulid, 'cloning', 'x'))->broadcastOn()->name)
        ->toBe("private-apps.{$context->app->ulid}");
});

it('marks a stage skipped when it does not apply to the app type', function () {
    $ssh = FakeSshService::install();
    $context = runnerContext(AppType::Static);

    app(StageRunner::class)->run($context, scriptStage(DeploymentStatus::Installing, 'deploy.detect', ['release' => '/tmp/r'], fn (AppType $t) => $t !== AppType::Static));

    expect($context->deployment->stages()->where('stage', 'installing')->sole()->status)->toBe(StageStatus::Skipped)
        ->and($ssh->scripts)->toBe([]);
});

it('fails the stage with a clear reason when the script fails', function () {
    FakeSshService::install()->respondTo('/./', new CommandResult(1, "npm ERR! missing script\n", false));
    $context = runnerContext();

    expect(fn () => app(StageRunner::class)->run($context, scriptStage(DeploymentStatus::Installing, 'deploy.detect', ['release' => '/tmp/r'])))
        ->toThrow(DeploymentFailed::class, 'The step failed.');

    $stage = $context->deployment->stages()->where('stage', 'installing')->sole();
    expect($stage->status)->toBe(StageStatus::Failed)->and($stage->output)->toContain('npm ERR! missing script');
});

it('fails the stage when the server stops answering', function () {
    FakeSshService::install()->failConnections();
    $context = runnerContext();

    expect(fn () => app(StageRunner::class)->run($context, scriptStage(DeploymentStatus::Cloning, 'deploy.detect', ['release' => '/tmp/r'])))
        ->toThrow(DeploymentFailed::class, 'Lost the connection to the server');
    expect($context->deployment->stages()->where('stage', 'cloning')->sole()->status)->toBe(StageStatus::Failed);
});

it('records the commit and detects the app type while cloning', function () {
    $files = base64_encode("package.json\npnpm-lock.yaml\nnext.config.js\n");
    $package = base64_encode(json_encode(['dependencies' => ['next' => '15.0.0', 'react' => '19.0.0'], 'scripts' => ['build' => 'next build', 'start' => 'next start']]));
    $ssh = FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, "::sha:: 3f2a9c1d\n::message:: Fix checkout\n", false))
        ->respondTo('/::files::/', new CommandResult(0, "::files:: {$files}\n::package:: {$package}\n", false));
    $context = runnerContext(AppType::Auto);

    app(StageRunner::class)->run($context, app(CloneStage::class));

    expect($context->deployment->fresh()->commit_sha)->toBe('3f2a9c1d')
        ->and($context->deployment->fresh()->commit_message)->toBe('Fix checkout')
        ->and($context->type)->toBe(AppType::NextJs)
        ->and($context->packageManager)->toBe('pnpm')
        ->and($context->app->fresh()->detected_type)->toBe(AppType::NextJs);
    $ssh->assertRanScriptContaining('git clone --depth 50');
});

it('fails cloning with the detection message when the type is unknown', function () {
    FakeSshService::install()->respondTo('/::files::/', new CommandResult(0, '::files:: '.base64_encode("README.md\n")."\n", false));
    $context = runnerContext(AppType::Auto);

    expect(fn () => app(StageRunner::class)->run($context, app(CloneStage::class)))
        ->toThrow(DeploymentFailed::class, "Couldn't tell what kind of app this is. Choose the type in the app settings.");
});

it('lets only team members listen to an app channel', function () {
    $context = runnerContext();
    $member = User::query()->whereKey(Team::query()->whereKey($context->app->team_id)->value('owner_id'))->sole();
    $stranger = User::factory()->withPersonalTeam()->create();

    expect((new ApplicationChannel)->join($member, $context->app->ulid))->toBeTrue()
        ->and((new ApplicationChannel)->join($stranger, $context->app->ulid))->toBeFalse()
        ->and((new ApplicationChannel)->join($member, '01NOTAREALULID000000000000'))->toBeFalse();
});
