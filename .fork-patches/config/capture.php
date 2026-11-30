<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Capture host (fork)
    |--------------------------------------------------------------------------
    |
    | Optional extra hostname that opens the phone expense-capture page as its
    | home page (for example exp.example.com). Leave empty to disable. The host
    | must also be listed in TRUSTED_HOSTS, and your reverse proxy must forward
    | it to this app. See README-FORK-PATCHES §30.
    |
    */

    'host' => env('CAPTURE_HOST'),

];
