<?php

declare(strict_types=1);

use App\Domains\WordPressSecurity\Intel\VersionRange;

function range_(string $from, bool $fromIn, string $to, bool $toIn): array
{
    return ['from_version' => $from, 'from_inclusive' => $fromIn, 'to_version' => $to, 'to_inclusive' => $toIn];
}

it('matches up to an inclusive upper bound', function () {
    expect(VersionRange::contains(range_('*', true, '1.2.3', true), '1.2.3'))->toBeTrue()
        ->and(VersionRange::contains(range_('*', true, '1.2.3', false), '1.2.3'))->toBeFalse()
        ->and(VersionRange::contains(range_('*', true, '1.2.3', true), '1.2.4'))->toBeFalse()
        ->and(VersionRange::contains(range_('*', true, '1.2.3', true), '0.1'))->toBeTrue();
});

it('honours the lower bound', function () {
    expect(VersionRange::contains(range_('2.0', true, '*', true), '1.9.9'))->toBeFalse()
        ->and(VersionRange::contains(range_('2.0', true, '*', true), '2.0.0'))->toBeTrue()
        ->and(VersionRange::contains(range_('2.0', false, '*', true), '2.0'))->toBeFalse();
});

it('treats short and long versions sensibly', function () {
    expect(VersionRange::contains(range_('1.0', true, '1.0', true), '1.0.0'))->toBeTrue()
        ->and(VersionRange::contains(range_('1.2.3', true, '1.2.4', true), '1.2.3.4'))->toBeTrue()
        ->and(VersionRange::contains(range_('*', true, '5.3.1', true), 'v5.0'))->toBeTrue();
});

it('never matches a version it cannot read', function (string $version) {
    expect(VersionRange::contains(range_('*', true, '*', true), $version))->toBeFalse();
})->with(['', 'trunk', '   ', 'abc.def']);

it('keeps pre-release versions below their release', function () {
    expect(VersionRange::contains(range_('*', true, '5.0', false), '5.0-beta'))->toBeTrue();
});
