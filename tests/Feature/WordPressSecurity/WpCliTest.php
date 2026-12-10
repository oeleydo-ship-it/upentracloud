<?php

declare(strict_types=1);

use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\WordPressSecurity\Cli\WpCli;
use App\Domains\WordPressSecurity\Cli\WpCliCommand;

beforeEach(fn () => $this->ssh = FakeSshService::install());

it('runs WP-CLI in a locked-down throwaway container', function () {
    $app = templateApp();

    app(WpCli::class)->run($app, [WpCliCommand::coreVersion()]);

    $script = $this->ssh->scripts[0]['script'];
    expect($script)
        ->toContain('--user 33:33')
        ->toContain('--cap-drop ALL')
        ->toContain('--security-opt no-new-privileges')
        ->toContain('--memory 256m')
        ->toContain('--cpus 0.5')
        ->toContain('--pids-limit 128')
        ->toContain('--network "container:$cid"')
        ->toContain('--volumes-from "$cid"')
        ->toContain('com.docker.compose.service=wordpress')
        ->toContain("com.docker.compose.project={$app->composeProject()}")
        ->toContain(config('wordpress_security.cli_image'))
        ->not->toContain('docker.sock')
        ->not->toContain('--privileged');
});

it('keeps the database password on the server', function () {
    app(WpCli::class)->run(templateApp(), [WpCliCommand::coreVersion()]);

    $script = $this->ssh->scripts[0]['script'];
    expect($script)->toContain('chmod 600')
        ->toContain("grep '^WORDPRESS_'")
        ->toContain('--env-file "$envf"')
        ->toContain('rm -f "$envf"');
});

it('skips plugin code for reads but loads it to activate', function () {
    expect(WpCliCommand::pluginList()->args)->toContain('--skip-plugins', '--skip-themes')
        ->and(WpCliCommand::pluginInstall('wordfence')->args)->toContain('--skip-plugins')
        ->and(WpCliCommand::pluginActivate('wordfence')->args)->not->toContain('--skip-plugins')
        ->and(WpCliCommand::pluginInstall('wordfence')->args)->not->toContain('--activate');
});

it('refuses slugs that are not plain plugin names', function (string $slug) {
    WpCliCommand::pluginUpdate($slug);
})->with(['x; rm -rf /', '../etc', '', '--activate', 'UPPER', str_repeat('a', 101)])->throws(InvalidArgumentException::class);

it('splits the output into one result per command', function () {
    $this->ssh->respondTo('/wp-cli|docker run/', new CommandResult(0, "##UPENTRA_CMD 0\n6.7.1\n##UPENTRA_EXIT 0 0\n##UPENTRA_CMD 1\nError: nope\n##UPENTRA_EXIT 1 1\n", false));

    $result = app(WpCli::class)->run(templateApp(), [WpCliCommand::coreVersion(), WpCliCommand::isInstalled()]);

    expect($result->running)->toBeTrue()
        ->and($result->results[0])->toBe(['exit' => 0, 'output' => '6.7.1'])
        ->and($result->results[1])->toBe(['exit' => 1, 'output' => 'Error: nope']);
});

it('says when the WordPress container is not running', function () {
    $this->ssh->respondTo('/docker run/', new CommandResult(0, "##UPENTRA_NOT_RUNNING\n", false));

    $result = app(WpCli::class)->run(templateApp(), [WpCliCommand::coreVersion()]);

    expect($result->running)->toBeFalse()->and($result->results)->toBe([]);
});

it('prints exactly the markers the parser reads', function () {
    app(WpCli::class)->run(templateApp(), [WpCliCommand::coreVersion()], checkSite: true);

    // The rendered script, after Blade, is what the server runs and prints.
    expect($this->ssh->scripts[0]['script'])
        ->toContain("echo '".WpCli::NOT_RUNNING."'")
        ->toContain("echo '".WpCli::CMD." 0'")
        ->toContain('echo "'.WpCli::EXIT.' 0 $code"')
        ->toContain('echo "'.WpCli::HTTP.' $(curl');
});
