<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The card id differs from the one in another field — Laravel's `different`
 * with the case ignored, because Postgres reads `ABC…` and `abc…` as the same
 * uuid: a partner that is the commander, or a partner's signature spell
 * that is the Oathbreaker's, spelled in another case. Fails with the
 * attribute's `validation.custom.<attribute>.different` message.
 */
final class DifferentCard implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $otherField) {}

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /** @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $other = $this->data[$this->otherField] ?? null;

        if (is_string($value) && is_string($other) && strcasecmp($value, $other) === 0) {
            $fail("validation.custom.{$attribute}.different")->translate();
        }
    }
}
