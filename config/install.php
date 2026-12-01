<?php

return [
    /*
    | Skip the first-run wizard and treat the app as installed. The test suite sets
    | this so ordinary feature tests aren't redirected to /install.
    */
    'assume_installed' => (bool) env('UPENTRA_ASSUME_INSTALLED', false),

    // Marker on the local disk (storage/app/private); survives cache clears and is
    // shared between releases in zero-downtime deploys.
    'marker' => env('UPENTRA_INSTALL_MARKER', 'installed.json'),
];
