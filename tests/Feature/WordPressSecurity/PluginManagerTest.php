<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\WordPressSecurity\Actions\QueuePluginAction;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Exceptions\PluginConflict;
use App\Domains\WordPressSecurity\Jobs\RunPluginAction;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Plugins\PluginDirectory;
use App\Domains\WordPressSecurity\Plugins\SecurityPluginCatalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(fn () => $this->ssh = FakeSshService::install());

/** @param  array<string, string>  $plugins  slug => status */
function pluginListOutput(array $plugins, int $index = 0): string
{
    $rows = array_map(fn ($slug, $status) => ['name' => $slug, 'title' => ucfirst($slug), 'status' => $status, 'version' => '1.0', 'update_version' => ''], array_keys($plugins), $plugins);

    return "##UPENTRA_CMD {$index}\n".json_encode($rows)."\n##UPENTRA_EXIT {$index} 0\n";
}

/** Fakes the site's plugins now, and what an action prints and leaves behind. */
function fakePlugins(FakeSshService $ssh, array $before, string $actionPattern = '', string $actionOutput = '', int $actionExit = 0, array $after = []): void
{
    fakeWordPress($ssh);
    if ($actionPattern !== '') {
        $ssh->respondTo($actionPattern, new CommandResult(0, "##UPENTRA_CMD 0\n{$actionOutput}\n##UPENTRA_EXIT 0 {$actionExit}\n".pluginListOutput($after, 1), false));
    }
    $ssh->respondTo("/'plugin' 'list'/", new CommandResult(0, pluginListOutput($before), false));
}

function runPluginAction(Application $app, string $slug, string $action, bool $confirm = false): WpSecurityAction
{
    Queue::fake();
    $record = app(QueuePluginAction::class)->handle($app, appOwner($app), $slug, $action, $confirm);
    app()->call([new RunPluginAction($record->id, $confirm), 'handle']);

    return $record->fresh();
}

it('installs a security plugin without activating it', function () {
    $app = templateApp();
    fakePlugins($this->ssh, ['akismet' => 'active'], "/'plugin' 'install' 'wordfence'/", 'Success: Installed 1 of 1 plugins.', after: ['akismet' => 'active', 'wordfence' => 'inactive']);

    $action = runPluginAction($app, 'wordfence', 'install');

    expect($action->status)->toBe(ActionStatus::Succeeded)
        ->and($action->message)->toBe('Wordfence is installed. Activate it when you are ready.')
        ->and(collect(WpSecurityState::for($app)->plugins)->firstWhere('slug', 'wordfence')['status'])->toBe('inactive')
        ->and(AuditLog::query()->where('action', 'wordpress.plugin_install')->exists())->toBeTrue();
    $this->ssh->assertRanScriptContaining("'plugin' 'install' 'wordfence'");
    expect(collect($this->ssh->scripts)->contains(fn ($s) => str_contains($s['script'], '--activate')))->toBeFalse();
});

it('does not reinstall a plugin that is already there', function () {
    $app = templateApp();
    fakePlugins($this->ssh, ['wordfence' => 'inactive']);

    $action = runPluginAction($app, 'wordfence', 'install');

    expect($action->status)->toBe(ActionStatus::Succeeded)
        ->and($action->message)->toBe('Wordfence is already installed.')
        ->and(collect($this->ssh->scripts)->contains(fn ($s) => str_contains($s['script'], "'install'")))->toBeFalse();
});

it('reports what WP-CLI said when an install fails', function () {
    $app = templateApp();
    fakePlugins($this->ssh, [], "/'plugin' 'install'/", "Warning: Could not create directory.\nError: No plugins installed.", 1, after: []);

    $action = runPluginAction($app, 'wordfence', 'install');

    expect($action->status)->toBe(ActionStatus::Failed)
        ->and($action->message)->toContain('Could not create directory');
});

it('fails when WordPress does not list the plugin after installing', function () {
    $app = templateApp();
    fakePlugins($this->ssh, [], "/'plugin' 'install'/", 'Success: Installed 1 of 1 plugins.', after: []);

    expect(runPluginAction($app, 'wordfence', 'install')->message)->toBe("WordPress didn't report Wordfence as installed after the install.");
});

it('refuses to activate an overlapping plugin unless confirmed', function () {
    $app = templateApp();
    WpSecurityState::for($app)->forceFill(['plugins' => [['slug' => 'wordfence', 'name' => 'Wordfence', 'status' => 'active', 'version' => '8.0', 'update_version' => null]]])->save();
    Queue::fake();

    try {
        app(QueuePluginAction::class)->handle($app, appOwner($app), 'better-wp-security', 'activate');
        $this->fail('Expected a conflict.');
    } catch (PluginConflict $e) {
        expect($e->conflicts)->toBe(['wordfence']);
    }

    app(QueuePluginAction::class)->handle($app, appOwner($app), 'better-wp-security', 'activate', confirmConflicts: true);
    Queue::assertPushed(RunPluginAction::class);
});

it('activates, deactivates and updates with the matching WP-CLI command', function (string $action, string $command, string $after) {
    $app = templateApp();
    fakePlugins($this->ssh, ['two-factor' => 'inactive'], "/'plugin' '{$command}' 'two-factor'/", 'Success.', after: ['two-factor' => $after]);

    expect(runPluginAction($app, 'two-factor', $action)->status)->toBe(ActionStatus::Succeeded);
    $this->ssh->assertRanScriptContaining("'plugin' '{$command}' 'two-factor'");
})->with([
    ['activate', 'activate', 'active'],
    ['deactivate', 'deactivate', 'inactive'],
    ['update', 'update', 'inactive'],
]);

it('only accepts catalog plugins and known actions', function (string $slug, string $action) {
    Queue::fake();
    $app = templateApp();

    expect(fn () => app(QueuePluginAction::class)->handle($app, appOwner($app), $slug, $action))->toThrow(ValidationException::class);
    expect($this->ssh->scripts)->toBe([]);
})->with([
    ['hello-dolly', 'install'],
    ['wordfence; rm -rf /', 'install'],
    ['wordfence', 'delete'],
]);

it('fails the action with the readiness message when WordPress is not ready', function () {
    $app = templateApp();
    $this->ssh->respondTo('/docker run/', new CommandResult(0, "##UPENTRA_NOT_RUNNING\n", false));

    $action = runPluginAction($app, 'wordfence', 'install');

    expect($action->status)->toBe(ActionStatus::Failed)
        ->and($action->message)->toContain("isn't running");
});

it('lists the six security plugins with their conflict groups', function () {
    $catalog = app(SecurityPluginCatalog::class);

    expect(array_column($catalog->all(), 'slug'))->toBe(['wordfence', 'better-wp-security', 'sucuri-scanner', 'wp-security-audit-log', 'limit-login-attempts-reloaded', 'two-factor'])
        ->and($catalog->conflicts('limit-login-attempts-reloaded', ['wordfence', 'sucuri-scanner']))->toBe(['wordfence'])
        ->and($catalog->conflicts('sucuri-scanner', ['wordfence']))->toBe([]);
});

it('looks up the latest version on WordPress.org and says unknown when it cannot', function () {
    Http::fake([
        'api.wordpress.org/plugins/info/1.2/*wordfence*' => Http::response(['version' => '8.1.0']),
        'api.wordpress.org/*' => Http::response('', 500),
    ]);

    expect(app(PluginDirectory::class)->latestVersion('wordfence'))->toBe('8.1.0')
        ->and(app(PluginDirectory::class)->latestVersion('two-factor'))->toBeNull();
});

it('looks up several plugins at once and remembers the answers', function () {
    Http::fake([
        'api.wordpress.org/plugins/info/1.2/*wordfence*' => Http::response(['version' => '8.1.0']),
        'api.wordpress.org/plugins/info/1.2/*sucuri-scanner*' => Http::response(['version' => '1.9']),
        'api.wordpress.org/*' => Http::response('', 500),
    ]);

    $versions = app(PluginDirectory::class)->latestVersions(['wordfence', 'sucuri-scanner', 'two-factor']);

    expect($versions)->toBe(['wordfence' => '8.1.0', 'sucuri-scanner' => '1.9', 'two-factor' => null]);
    Http::assertSentCount(3);

    app(PluginDirectory::class)->latestVersions(['wordfence', 'sucuri-scanner']);
    Http::assertSentCount(3);
});

it('checks for overlaps again against what WordPress lists now', function () {
    $app = templateApp();
    fakePlugins($this->ssh, ['wordfence' => 'active', 'better-wp-security' => 'inactive'], "/'plugin' 'activate' 'better-wp-security'/", 'Success.', after: ['better-wp-security' => 'active']);

    $action = runPluginAction($app, 'better-wp-security', 'activate');

    expect($action->status)->toBe(ActionStatus::Failed)
        ->and($action->message)->toContain('Wordfence');
    expect(collect($this->ssh->scripts)->contains(fn (array $s) => str_contains($s['script'], "'plugin' 'activate'")))->toBeFalse();

    expect(runPluginAction($app, 'better-wp-security', 'activate', confirm: true)->status)->toBe(ActionStatus::Succeeded);
});

it('reports a failed plugin list instead of saying the plugin is missing', function () {
    $app = templateApp();
    fakeWordPress($this->ssh);
    $this->ssh->respondTo("/'plugin' 'list'/", new CommandResult(0, "##UPENTRA_CMD 0\nError: database gone\n##UPENTRA_EXIT 0 1\n", false));

    $action = runPluginAction($app, 'two-factor', 'deactivate');

    expect($action->status)->toBe(ActionStatus::Failed)
        ->and($action->message)->toContain('database gone');
});

it('does not let a stuck plugin change lock the app forever', function () {
    $app = templateApp();
    $stuck = WpSecurityAction::withoutTeamScope()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'kind' => 'plugin_install', 'target' => 'wordfence', 'status' => ActionStatus::Queued]);
    $stuck->forceFill(['created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30)])->save();
    Queue::fake();

    app(QueuePluginAction::class)->handle($app, appOwner($app), 'two-factor', 'install');

    expect($stuck->fresh()->status)->toBe(ActionStatus::Failed);
});
