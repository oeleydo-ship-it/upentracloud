<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Actions\Rollback;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Actions\InstallTemplate;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    FakeDns::install();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->template = Template::factory()->create(['name' => 'Ghost', 'slug' => 'ghost', 'ready_path' => '/ghost', 'ready_timeout' => 300]);
});

function installGhost(): Application
{
    return app(InstallTemplate::class)->handle(
        Team::query()->whereKey(test()->owner->current_team_id)->sole(),
        test()->owner,
        test()->template,
        ['server' => test()->server->ulid, 'name' => 'blog', 'values' => []],
    );
}

function allScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

it('deploys a template app without git, install or build', function () {
    $app = installGhost();

    $deployment = $app->deployments()->sole();
    expect($deployment->status)->toBe(DeploymentStatus::Completed, (string) $deployment->failure_reason)
        ->and($deployment->stages()->pluck('status', 'stage')->map->value->all())
        ->toBe(['cloning' => 'done', 'installing' => 'skipped', 'building' => 'skipped', 'deploying' => 'done', 'testing' => 'done'])
        ->and($app->fresh()->active_color)->toBe('blue');

    $scripts = allScripts($this->ssh);
    expect($scripts)->not->toContain('git clone')
        ->toContain("docker compose -p 'blog-app' config --quiet")
        ->toContain("docker compose -p 'blog-app' pull --quiet")
        ->toContain('The registry refused access.', 'The image tag or server architecture is unavailable.')
        ->toContain('Retrying in')
        ->toContain("docker compose -p 'blog-app' up -d --remove-orphans")
        ->toContain("docker compose -p 'blog-app' ps --all")
        ->toContain("'server 127.0.0.1:{$app->port_blue};'")
        ->toContain("'http://127.0.0.1:{$app->port_blue}/ghost'");
});

it('keeps generated secrets out of scripts and output and sends them over SFTP', function () {
    $app = installGhost();
    $secret = $app->production()->variables()->where('key', 'APP_SECRET')->value('value');
    $deployment = $app->deployments()->sole();

    $env = $this->ssh->files["/root/.upentra/uploads/{$deployment->ulid}.env"];
    expect($env)->toContain("APP_SECRET='{$secret}'")
        ->toContain("UPENTRA_PORT='{$app->port_blue}'")
        ->toContain("UPENTRA_URL='https://")
        ->and(allScripts($this->ssh))->not->toContain($secret)
        ->and(DeploymentStage::query()->pluck('output')->implode("\n"))->not->toContain($secret);
});

it('keeps the same compose project across deploys so volumes are reused', function () {
    $app = installGhost();

    app(QueueDeployment::class)->handle($app->fresh(), 'redeploy');

    expect(substr_count(allScripts($this->ssh), "docker compose -p 'blog-app' up -d"))->toBe(2)
        ->and(allScripts($this->ssh))->not->toContain("'blog-green'")
        ->and(allScripts($this->ssh))->not->toContain("-p 'blog' ");
});

it('explains when the app does not come up in time', function () {
    $this->ssh->respondTo('/::ready::/', new CommandResult(1, "::http:: 000\nghost-1 | Error: connect ECONNREFUSED db:3306\n", false));

    $deployment = installGhost()->deployments()->sole();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toBe("Ghost didn't start within 300 seconds. See the Testing output.")
        ->and($deployment->stages()->where('stage', 'testing')->value('output'))->toContain('ECONNREFUSED');
});

it('fails clearly when an edited value can not be written', function (string $value) {
    $app = installGhost();
    $app->production()->variables()->where('key', 'APP_SECRET')->update(['value' => encrypt($value, false)]);

    $deployment = app(QueueDeployment::class)->handle($app->fresh(), 'redeploy');

    expect($deployment->fresh()->failure_reason)->toBe("APP_SECRET can't contain quotes or line breaks, or end with a backslash. Change it in the Environment tab, then deploy again.");
})->with(["it's", "carriage\rreturn", "two\nlines", 'ends with \\']);

it('does not offer rollback for marketplace apps', function () {
    $app = installGhost();
    app(QueueDeployment::class)->handle($app->fresh(), 'redeploy');
    $first = $app->deployments()->oldest('id')->first();

    expect(fn () => app(Rollback::class)->handle($app->fresh(), $first, $this->owner))
        ->toThrow(ValidationException::class);
});

it('removes containers and their data when the app is deleted', function () {
    $app = installGhost();

    app(DeleteApplication::class)->handle($app->fresh(), $this->owner);

    expect(allScripts($this->ssh))->toContain('projects+=("$slug-app")', 'docker volume rm "$volume"', 'label=com.docker.compose.project=$project');
    expect(Application::withoutTeamScope()->withTrashed()->find($app->id))->toBeNull();
});

it('names compose projects so a marketplace app can never share one with another app', function () {
    $git = Application::factory()->type(AppType::Docker)->create(['slug' => 'shop', 'server_id' => $this->server->id, 'team_id' => $this->server->team_id]);
    $template = Application::factory()->create(['slug' => 'shop-blue', 'server_id' => $this->server->id, 'team_id' => $this->server->team_id]);
    $template->forceFill(['source' => 'template'])->save();

    expect($template->composeProject())->toBe('shop-blue-app')
        ->and([$git->composeProject('blue'), $git->composeProject('green')])->toBe(['shop-blue', 'shop-green'])
        ->and($template->composeProject())->not->toBeIn([$git->composeProject('blue'), $git->composeProject('green')]);
});
