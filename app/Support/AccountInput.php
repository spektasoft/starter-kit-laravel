<?php

namespace App\Support;

use App\Rules\BcryptPasswordLength;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

final class AccountInput
{
    public const EMAIL_RULES = ['bail', 'string', 'email', 'max:255'];

    /** @return list<string|Password|ValidationRule> */
    public static function passwordRules(): array
    {
        return [
            'bail',
            'string',
            'not_regex:/\x00/',
            new BcryptPasswordLength,
            Password::default(),
        ];
    }
}
