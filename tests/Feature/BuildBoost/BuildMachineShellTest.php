<?php

declare(strict_types=1);

use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Services\PhpseclibBuildMachineShell;
use App\Domains\BuildBoost\Testing\FakeBuildMachineShell;
use App\Domains\Ssh\Data\CommandResult;

it('binds the phpseclib shell by default', function () {
    expect(app(BuildMachineShell::class))->toBeInstanceOf(PhpseclibBuildMachineShell::class);
});

it('replays scripted results and records scripts and uploads', function () {
    $shell = FakeBuildMachineShell::install()->respondTo('/npm ci/', new CommandResult(1, "npm ERR!\n", false));
    $machine = new BuildMachine(['ipv4' => '203.0.113.5']);
    $seen = '';

    $result = app(BuildMachineShell::class)->runScript($machine, "cd /x\nnpm ci\n", function (string $chunk) use (&$seen) {
        $seen .= $chunk;
    }, 600);
    app(BuildMachineShell::class)->upload($machine, 'SECRET=1', '/root/build/.env.node');

    expect($result->exitCode)->toBe(1)
        ->and($seen)->toBe("npm ERR!\n")
        ->and($shell->uploads)->toBe([['path' => '/root/build/.env.node', 'contents' => 'SECRET=1', 'mode' => 0600]]);
    $shell->assertRanScriptContaining('npm ci');
});

it('throws BuildMachineLost once the connection is lost', function () {
    FakeBuildMachineShell::install()->loseConnection();

    app(BuildMachineShell::class)->runScript(new BuildMachine, 'true', null, 60);
})->throws(BuildMachineLost::class, 'Lost the connection to the build machine. Nothing was charged for it. Deploy again.');

it('reports readiness from its ready flag', function () {
    $shell = FakeBuildMachineShell::install();
    expect(app(BuildMachineShell::class)->isReady(new BuildMachine))->toBeTrue();

    $shell->ready = false;
    expect(app(BuildMachineShell::class)->isReady(new BuildMachine))->toBeFalse();
});
