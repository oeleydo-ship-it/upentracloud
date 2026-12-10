<?php

declare(strict_types=1);

use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Services\WordPressReadiness;
use Illuminate\Contracts\Cache\LockTimeoutException;

beforeEach(fn () => $this->ssh = FakeSshService::install());

/** Output of the readiness batch: `wp core is-installed`, `wp option get siteurl`, then the HTTP check. */
function readinessOutput(int $installed, string $siteUrl, int $siteUrlExit = 0, string $http = '200'): CommandResult
{
    return new CommandResult(0, "##UPENTRA_CMD 0\n\n##UPENTRA_EXIT 0 {$installed}\n##UPENTRA_CMD 1\n{$siteUrl}\n##UPENTRA_EXIT 1 {$siteUrlExit}\n##UPENTRA_HTTP {$http}\n", false);
}

it('waits for a deployment in progress without touching the server', function () {
    $app = templateApp();
    Deployment::factory()->create(['application_id' => $app->id, 'team_id' => $app->team_id, 'status' => DeploymentStatus::Deploying]);

    $readiness = app(WordPressReadiness::class)->check($app, fresh: true);

    expect($readiness['state'])->toBe('deploying')
        ->and($readiness['message'])->toBe('Security monitoring will become available after WordPress deployment is completed.')
        ->and($this->ssh->scripts)->toBe([]);
});

it('reports a server that is not ready', function () {
    $app = templateApp();
    $app->server->forceFill(['status' => ServerStatus::Provisioning])->save();

    expect(app(WordPressReadiness::class)->check($app->fresh(), fresh: true)['state'])->toBe('server_unavailable');
});

it('reports a stopped app', function () {
    $this->ssh->respondTo('/docker run/', new CommandResult(0, "##UPENTRA_NOT_RUNNING\n", false));

    expect(app(WordPressReadiness::class)->check(templateApp(), fresh: true)['state'])->toBe('not_running');
});

it('asks to finish the WordPress installer first', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 1, siteUrl: 'http://example.test'));

    expect(app(WordPressReadiness::class)->check(templateApp(), fresh: true)['state'])->toBe('not_installed');
});

it('reports a database WordPress cannot reach', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 1, siteUrl: 'Error: Error establishing a database connection.', siteUrlExit: 1));

    expect(app(WordPressReadiness::class)->check(templateApp(), fresh: true)['state'])->toBe('db_unreachable');
});

it('reports a site that does not answer', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 0, siteUrl: 'http://example.test', http: '502'));

    expect(app(WordPressReadiness::class)->check(templateApp(), fresh: true)['state'])->toBe('site_unreachable');
});

it('is ready when WordPress, WP-CLI, the database and the site all answer', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 0, siteUrl: 'http://example.test', http: '302'));
    $app = templateApp();

    $readiness = app(WordPressReadiness::class)->check($app, fresh: true);

    expect($readiness['state'])->toBe('ready')
        ->and(collect($readiness['checks'])->every(fn (array $check) => $check['ok']))->toBeTrue()
        ->and(WpSecurityState::for($app)->readiness['state'])->toBe('ready');
});

it('reuses a recent check instead of asking the server again', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 0, siteUrl: 'http://example.test'));
    $app = templateApp();

    app(WordPressReadiness::class)->check($app);
    app(WordPressReadiness::class)->check($app);

    expect($this->ssh->scripts)->toHaveCount(1);
});

it('says the server is busy, not unreachable, when another task holds it', function () {
    $this->ssh->throwOnConnect(new SshException('Another task is still running on this server.', previous: new LockTimeoutException));

    $readiness = app(WordPressReadiness::class)->check(templateApp(), fresh: true);

    expect($readiness['state'])->toBe('server_busy')
        ->and($readiness['message'])->toContain('Another task');
});

it('answers from the last check without touching the server', function () {
    $this->ssh->respondTo('/docker run/', readinessOutput(installed: 0, siteUrl: 'http://example.test'));
    $app = templateApp();

    expect(app(WordPressReadiness::class)->current($app)['state'])->toBe('checking');
    expect($this->ssh->scripts)->toBeEmpty();

    app(WordPressReadiness::class)->check($app, fresh: true);

    expect(app(WordPressReadiness::class)->current($app)['state'])->toBe('ready');
});

it('reports a deploy in progress even before any check', function () {
    $app = templateApp();
    Deployment::factory()->create(['application_id' => $app->id, 'team_id' => $app->team_id, 'status' => DeploymentStatus::Building]);

    expect(app(WordPressReadiness::class)->current($app)['state'])->toBe('deploying');
});
