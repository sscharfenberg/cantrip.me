<?php

namespace App\Rules;

use App\Models\DefaultCard;
use App\Services\DeckService;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * One entry of `command_zone_printings` (oracle id → printing id): the
 * printing a command-zone card takes in place of its newest when the request
 * adds it ({@see DeckService::setCommandZone}) — the one a pasted line named,
 * or the one whose flavor name the picker found the card by. The key must be
 * one of the request's command-zone cards (`commander_id`, `companion_id`,
 * `signature_spell_id`, `partner_signature_spell_id`), the value a printing
 * of that card.
 */
final class CommandZonePrinting implements DataAwareRule, ValidationRule
{
    /** The fields that carry the command zone's cards. */
    private const COMMAND_ZONE_FIELDS = ['commander_id', 'companion_id', 'signature_spell_id', 'partner_signature_spell_id'];

    /** @var array<array-key, mixed> */
    private array $data = [];

    /** @param  array<array-key, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /** @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $oracleId = Str::after($attribute, '.');
        $commandZone = array_map(fn (string $field): mixed => $this->data[$field] ?? null, self::COMMAND_ZONE_FIELDS);

        // The uuid check comes first: Postgres refuses a malformed uuid with
        // an error, not an empty result.
        if (! is_string($value)
            || ! Str::isUuid($value)
            || ! in_array($oracleId, $commandZone, true)
            || DefaultCard::query()->whereKey($value)->value('oracle_id') !== $oracleId) {
            $fail('validation.custom.deck_list.printing_mismatch')->translate();
        }
    }
}
