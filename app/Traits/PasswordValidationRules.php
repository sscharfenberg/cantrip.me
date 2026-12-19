<?php

namespace App\Traits;

use App\Rules\PasswordEntropy;
use Illuminate\Contracts\Validation\ValidationRule;

trait PasswordValidationRules
{
    /**
     * Get the shared password validation rules.
     *
     * Centralises the password requirements (length + entropy check) so they
     * stay consistent across registration and password reset flows. The
     * upper bound keeps zxcvbn's cost bounded; see {@see PasswordEntropy::MAX_LENGTH}.
     *
     * @return list<ValidationRule|string>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', 'min:8', 'max:'.PasswordEntropy::MAX_LENGTH, new PasswordEntropy];
    }
}
