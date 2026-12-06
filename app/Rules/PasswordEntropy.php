<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use ZxcvbnPhp\Zxcvbn;

class PasswordEntropy implements ValidationRule
{
    /**
     * The longest password zxcvbn is asked to score. Its cost grows far
     * faster than the input (a thousand characters take seconds of CPU),
     * so anything longer is left to the `max` rule and never scored.
     */
    public const MAX_LENGTH = 128;

    /**
     * Validate that a password meets the minimum entropy threshold.
     *
     * Uses zxcvbn to estimate real-world password strength. Rejects
     * passwords with a score below 3 (out of 0-4), which corresponds
     * roughly to "safely unguessable" against offline attacks.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || mb_strlen($value) > self::MAX_LENGTH) {
            return;
        }

        $zxcvbn = new Zxcvbn;
        $entropy = $zxcvbn->passwordStrength($value);
        if ($entropy['score'] < 3) {
            $fail('validation.custom.password.entropy')->translate();
        }
    }
}
