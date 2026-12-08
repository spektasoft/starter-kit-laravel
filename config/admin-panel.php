<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin Panel Access
    |--------------------------------------------------------------------------
    |
    | By default, panel access requires explicit admission, verified email,
    | and completed session MFA. Disable this setting to let any signed-in
    | user enter the panel. Resource policies and permissions still apply.
    |
    */

    'restrict_access' => env('ADMIN_PANEL_RESTRICT_ACCESS', true),

];
