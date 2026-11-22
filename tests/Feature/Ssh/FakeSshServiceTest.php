<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Testing\FakeSshService;

it('records commands, scripts and uploads and replays scripted results', function () {
    $fake = FakeSshService::install();
    $server = Server::factory()->ready()->create();
    $fake->respondTo('/uptime/', new CommandResult(0, 'up 3 days', false));

    $ssh = app(SshService::class);
    $chunks = [];
    $result = $ssh->execute($server, 'uptime', function (string $chunk) use (&$chunks) {
        $chunks[] = $chunk;
    });
    $ssh->runScript($server, "#!/usr/bin/env bash\necho provisioned");
    $ssh->upload($server, 'hello', '/etc/upentra/x');

    expect($result->output)->toBe('up 3 days')
        ->and($result->successful())->toBeTrue()
        ->and($chunks)->toBe(['up 3 days'])
        ->and($ssh->download($server, '/etc/upentra/x'))->toBe('hello')
        ->and($ssh->checkConnection($server))->toBeTrue();

    $fake->assertRan('uptime');
    $fake->assertRanScriptContaining('echo provisioned');
});

it('defaults to success with empty output', function () {
    FakeSshService::install();

    expect(app(SshService::class)->execute(Server::factory()->ready()->create(), 'true')->exitCode)->toBe(0);
});

it('can simulate unreachable servers', function () {
    $fake = FakeSshService::install();
    $fake->failConnections();
    $server = Server::factory()->ready()->create();

    expect(app(SshService::class)->checkConnection($server))->toBeFalse()
        ->and(fn () => app(SshService::class)->execute($server, 'true'))->toThrow(SshException::class);
});

it('reports failure through the exit code', function () {
    expect((new CommandResult(2, 'nope', false))->successful())->toBeFalse()
        ->and((new CommandResult(0, '', true))->successful())->toBeFalse();
});
