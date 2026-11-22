<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Pipeline\PipelineFactory;

it('runs the five stages in order', function () {
    expect(array_map(fn ($s) => $s->name(), app(PipelineFactory::class)->stages()))
        ->toBe(DeploymentStatus::stages());
});

it('skips install and build where a type has nothing to install or build', function (AppType $type, array $runs) {
    expect(app(PipelineFactory::class)->runsFor($type))->toBe($runs);
})->with([
    'laravel' => [AppType::Laravel, ['cloning' => true, 'installing' => true, 'building' => true, 'deploying' => true, 'testing' => true]],
    'nextjs' => [AppType::NextJs, ['cloning' => true, 'installing' => true, 'building' => true, 'deploying' => true, 'testing' => true]],
    'react' => [AppType::React, ['cloning' => true, 'installing' => true, 'building' => true, 'deploying' => true, 'testing' => true]],
    'node' => [AppType::Node, ['cloning' => true, 'installing' => true, 'building' => true, 'deploying' => true, 'testing' => true]],
    'docker' => [AppType::Docker, ['cloning' => true, 'installing' => false, 'building' => false, 'deploying' => true, 'testing' => true]],
    'static' => [AppType::Static, ['cloning' => true, 'installing' => false, 'building' => false, 'deploying' => true, 'testing' => true]],
]);
