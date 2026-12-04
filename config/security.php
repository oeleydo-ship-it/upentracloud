<?php

return [

    /*
    | A super admin controls every team, provider token and server, so their sessions end
    | after this many minutes without a request, whatever SESSION_LIFETIME is.
    */
    'super_admin_idle_minutes' => (int) env('SUPER_ADMIN_IDLE_MINUTES', 30),

    /*
    | How long a password or 2FA confirmation lasts before root-level tools (the terminal,
    | file writes, consoles and deletes) ask again.
    */
    'step_up_seconds' => 900,

];
