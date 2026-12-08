<?php

namespace App\Actions\Fortify;

use App\Support\AccountInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return list<string|Password|ValidationRule>
     */
    protected function passwordRules(): array
    {
        return ['required', ...AccountInput::passwordRules(), 'confirmed'];
    }
}
