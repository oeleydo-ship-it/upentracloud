<?php

return [
    /*
    | Add new marketplace templates from database/templates/*.yaml whenever `php artisan migrate`
    | runs, so every deploy keeps the marketplace filled without a manual `db:seed`. Existing
    | templates are never changed. The test suite turns this off so tests start with no templates.
    */
    'sync_on_migrate' => (bool) env('MARKETPLACE_SYNC_ON_MIGRATE', true),
];
