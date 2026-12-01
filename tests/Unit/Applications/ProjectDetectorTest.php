<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Exceptions\DetectionFailed;
use App\Domains\Applications\Services\ProjectDetector;

it('detects the project type', function (array $files, ?array $package, AppType $expected) {
    expect((new ProjectDetector)->detect($files, $package))->toBe($expected);
})->with([
    'laravel' => [['artisan', 'composer.json', 'package.json'], ['scripts' => ['build' => 'vite build']], AppType::Laravel],
    'docker compose' => [['compose.yaml', 'package.json'], ['scripts' => ['start' => 'node x']], AppType::Docker],
    'dockerfile' => [['Dockerfile'], null, AppType::Docker],
    'next in deps' => [['package.json'], ['dependencies' => ['next' => '15', 'react' => '19']], AppType::NextJs],
    'next in dev deps' => [['package.json'], ['devDependencies' => ['next' => '15']], AppType::NextJs],
    'vite react' => [['package.json', 'index.html'], ['dependencies' => ['react' => '19'], 'devDependencies' => ['vite' => '6'], 'scripts' => ['build' => 'vite build', 'start' => 'vite']], AppType::React],
    'cra react' => [['package.json'], ['dependencies' => ['react' => '18', 'react-scripts' => '5'], 'scripts' => ['start' => 'react-scripts start']], AppType::React],
    'react with own server' => [['package.json'], ['dependencies' => ['react' => '19', 'express' => '4'], 'devDependencies' => ['vite' => '6'], 'scripts' => ['start' => 'node server.js']], AppType::Node],
    'node' => [['package.json'], ['scripts' => ['start' => 'node index.js']], AppType::Node],
    'static' => [['index.html', 'style.css'], null, AppType::Static],
]);

it('refuses to guess', function () {
    expect(fn () => (new ProjectDetector)->detect(['README.md'], null))
        ->toThrow(DetectionFailed::class, "Couldn't tell what kind of app this is. Choose the type in the app settings.");
});

it('picks the package manager from the lockfile', function (array $files, string $expected) {
    expect((new ProjectDetector)->packageManager($files))->toBe($expected);
})->with([
    [['pnpm-lock.yaml', 'package.json'], 'pnpm'],
    [['bun.lockb'], 'bun'],
    [['bun.lock'], 'bun'],
    [['yarn.lock'], 'yarn'],
    [['package-lock.json'], 'npm'],
    [['package.json'], 'npm'],
]);

it('knows where a static React build ends up', function () {
    expect((new ProjectDetector)->buildDirectory(['devDependencies' => ['vite' => '6']]))->toBe('dist')
        ->and((new ProjectDetector)->buildDirectory(['dependencies' => ['react-scripts' => '5']]))->toBe('build');
});

it('lets a runnable repository deploy as the chosen type', function (AppType $type, array $files, ?array $package) {
    expect((new ProjectDetector)->mismatch($type, $files, $package))->toBeNull();
})->with([
    'next with start' => [AppType::NextJs, ['package.json'], ['dependencies' => ['next' => '15'], 'scripts' => ['start' => 'next start']]],
    'node with start' => [AppType::Node, ['package.json'], ['scripts' => ['start' => 'node server.js']]],
    'react needs no start' => [AppType::React, ['package.json'], ['devDependencies' => ['vite' => '6']]],
    'static' => [AppType::Static, ['index.html'], null],
]);

it('points a Vite SPA set to Next.js at the React type', function () {
    // The shape of an AI Studio export: Vite + React, no next, no start script.
    $package = [
        'dependencies' => ['react' => '19', 'vite' => '8', 'express' => '4'],
        'scripts' => ['dev' => 'vite --port=3000', 'build' => 'vite build', 'preview' => 'vite preview'],
    ];

    expect((new ProjectDetector)->mismatch(AppType::NextJs, ['package.json', 'index.html', 'vite.config.ts'], $package))
        ->toBe("This app is set to Next.js, but the repository doesn't depend on next. It looks like a React (static build) app: change the app type to React (static build) (or Detect automatically) in Settings, then deploy again.");
});

it('asks for a start script when a Next.js or Node app has none', function () {
    $detector = new ProjectDetector;

    expect($detector->mismatch(AppType::NextJs, ['package.json'], ['dependencies' => ['next' => '15'], 'scripts' => ['build' => 'next build']]))
        ->toBe('This app is set to Next.js, but package.json has no "start" script, so there\'s nothing to run. Add "start": "next start" to package.json, or change the app type in Settings, then deploy again.')
        ->and($detector->mismatch(AppType::Node, ['package.json'], ['scripts' => ['build' => 'tsc']]))
        ->toStartWith('This app is set to Node.js, but package.json has no "start" script')
        ->and($detector->mismatch(AppType::Node, ['index.html'], null))
        ->toStartWith('This app is set to Node.js, but the repository has no package.json. It looks like a Static site app');
});
