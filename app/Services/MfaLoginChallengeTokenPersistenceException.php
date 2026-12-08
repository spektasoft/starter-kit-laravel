<?php

namespace App\Services;

use RuntimeException;

class MfaLoginChallengeTokenPersistenceException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('MFA login token persistence failed.');
    }
}
