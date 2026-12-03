<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Artisan
    |--------------------------------------------------------------------------
    |
    | Determines whether Artisan commands are allowed to run via the API.
    | Setting it to false disables this functionality. Disabling it can
    | help improve security by limiting potential entry points.
    |
    */

    'artisan' => false,

    /*
    |--------------------------------------------------------------------------
    | API Key
    |--------------------------------------------------------------------------
    |
    | The API key required for authentication purpose. This should be set
    | to a random string to ensure that all commands are secure. This
    | helps prevent unauthorized access to the API.
    |
    */

    'key' => env('API_KEY', null),

    /*
    |--------------------------------------------------------------------------
    | API Limit Per Minute
    |--------------------------------------------------------------------------
    |
    | The number of API requests allowed per minute. This value is used for
    | rate limiting to prevent abuse and ensure the API remains available
    | for all users.
    |
    */

    'limit_per_minute' => env('API_LIMIT_PER_MINUTE', 5),

    'login_token_lifetime' => max(1, (int) env('API_LOGIN_TOKEN_LIFETIME', 1440)),

    /*
    |--------------------------------------------------------------------------
    | MFA Login Challenge
    |--------------------------------------------------------------------------
    |
    | The dedicated key must be generated independently from APP_KEY. The
    | challenge lifetime is measured in seconds and defaults to five minutes.
    |
    */

    'mfa_login_challenge_key' => env('MFA_LOGIN_CHALLENGE_KEY'),
    'mfa_login_challenge_lifetime' => (int) env('MFA_LOGIN_CHALLENGE_LIFETIME', 300),
];
