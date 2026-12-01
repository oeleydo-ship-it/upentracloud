<?php

declare(strict_types=1);

use App\Domains\Deployments\Enums\DeploymentStatus as S;

it('moves forward through the stages, can skip ahead, and can always fail', function (S $from, S $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [S::Queued, S::Cloning, true],
    [S::Queued, S::Deploying, true],   // rollback skips clone/install/build
    [S::Queued, S::Cancelled, true],
    [S::Cloning, S::Installing, true],
    [S::Installing, S::Deploying, true], // nothing to build
    [S::Deploying, S::Testing, true],
    [S::Testing, S::Completed, true],
    [S::Building, S::Failed, true],
    [S::Testing, S::Cloning, false],
    [S::Cloning, S::Cancelled, true],
    [S::Deploying, S::Cancelled, false],
    [S::Completed, S::Failed, false],
    [S::Failed, S::Queued, false],
    [S::Cancelled, S::Cloning, false],
]);

it('knows which statuses are finished', function () {
    expect(S::Completed->isFinished())->toBeTrue()
        ->and(S::Failed->isFinished())->toBeTrue()
        ->and(S::Cancelled->isFinished())->toBeTrue()
        ->and(S::Building->isFinished())->toBeFalse();
});

it('lists the pipeline stages in order', function () {
    expect(S::stages())->toBe([S::Cloning, S::Installing, S::Building, S::Deploying, S::Testing]);
});
