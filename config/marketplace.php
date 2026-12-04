<?php

return [
    /*
    | Bring the marketplace in line with database/templates/*.yaml whenever `php artisan migrate`
    | runs: new templates are added, and templates no admin has edited follow their files. The
    | test suite turns this off so tests start with no templates.
    */
    'sync_on_migrate' => (bool) env('MARKETPLACE_SYNC_ON_MIGRATE', true),

    /*
    | The server the nightly smoke test installs every template on (its ULID). Leave empty to
    | turn the smoke test off. Use a server that runs nothing else, in a team on a plan with
    | unlimited deploys.
    */
    'smoke_server' => env('MARKETPLACE_SMOKE_SERVER') ?: null,
];
