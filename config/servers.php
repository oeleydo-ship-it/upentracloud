<?php

return [
    /*
    | Allow bring-your-own servers on private, loopback or reserved addresses.
    | Only for local development (e.g. the docker test server). Never in production:
    | platform workers would SSH into internal networks.
    */
    'allow_private_byo_addresses' => (bool) env('ALLOW_PRIVATE_BYO_ADDRESSES', false),
];
