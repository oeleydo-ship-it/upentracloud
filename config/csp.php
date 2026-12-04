<?php

$reverbHost = env('VITE_REVERB_HOST');
$reverbPort = env('VITE_REVERB_PORT');
$reverbSocket = $reverbHost
    ? (env('VITE_REVERB_SCHEME', 'https') === 'https' ? 'wss' : 'ws').'://'.$reverbHost.($reverbPort ? ':'.$reverbPort : '')
    : null;

return [

    /*
    | report-only: browsers report violations to /csp-report but block nothing. Run it like
    | this for a week, check the logs for "CSP violation", then switch to enforce.
    | enforce: violations are blocked. off: no policy header at all.
    */
    'mode' => env('CSP_MODE', 'report-only'),

    /*
    | Extra origins scripts may connect to, besides the panel itself: the Reverb socket the
    | frontend was built with, plus CSP_CONNECT_SRC (comma-separated).
    */
    'connect_src' => array_values(array_filter([
        $reverbSocket,
        ...array_map('trim', explode(',', (string) env('CSP_CONNECT_SRC', ''))),
    ])),

];
