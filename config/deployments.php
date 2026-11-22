<?php

return [

    // Seconds a deploy waits for an earlier deploy of the same app to finish.
    'lock_wait' => (int) env('DEPLOY_LOCK_WAIT', 3600),

    // Successful releases kept on the server for rollback (spec §10.3).
    'keep_releases' => 5,

    // Every app's nginx site also answers to {slug}.{internal_domain}; health checks
    // use it as the Host header, so they work before any public domain points here.
    'internal_domain' => 'upentra.internal',

];
