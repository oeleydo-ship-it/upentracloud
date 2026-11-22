<?php

declare(strict_types=1);

use App\Domains\Servers\Enums\ServerStatus as S;

it('allows only the documented transitions', function (S $from, S $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [S::Pending, S::Creating, true],
    [S::Pending, S::Connecting, true],
    [S::Pending, S::Ready, false],
    [S::Creating, S::WaitingForIp, true],
    [S::WaitingForIp, S::Connecting, true],
    [S::Connecting, S::Provisioning, true],
    [S::Provisioning, S::Ready, true],
    [S::Provisioning, S::Failed, true],
    [S::Ready, S::Offline, true],
    [S::Ready, S::Creating, false],
    [S::Offline, S::Ready, true],
    [S::Failed, S::Provisioning, true],
    [S::Failed, S::Ready, false],
    [S::Deleting, S::Deleted, true],
    [S::Deleted, S::Ready, false],
    [S::Deleted, S::Deleting, false],
]);

it('lets every non-terminal status move to deleting', function () {
    foreach (S::cases() as $status) {
        if (in_array($status, [S::Deleting, S::Deleted], true)) {
            continue;
        }

        expect($status->canTransitionTo(S::Deleting))->toBeTrue("{$status->value} → deleting");
    }
});

it('marks only deleted as terminal', function () {
    expect(S::Deleted->isTerminal())->toBeTrue()
        ->and(S::Failed->isTerminal())->toBeFalse();
});
