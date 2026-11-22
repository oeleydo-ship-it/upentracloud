<?php

declare(strict_types=1);

arch('no debug calls')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('controllers do not use the DB facade')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');

// Pest resolves the wildcard eagerly, so register the rule only once an Enums folder exists.
if (glob(dirname(__DIR__, 2).'/app/Domains/*/Enums') !== []) {
    arch('domain enums are enums')
        ->expect('App\Domains\*\Enums')
        ->toBeEnums();
}

arch('domain code uses strict types')
    ->expect('App\Domains')
    ->toUseStrictTypes();

arch('domains do not depend on HTTP controllers')
    ->expect('App\Domains')
    ->not->toUse('App\Http\Controllers');
