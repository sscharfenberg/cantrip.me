<?php

namespace App\Http\Requests\Decks;

use App\Enums\CardFormat;
use App\Http\Controllers\Decks\DecksController;
use App\Models\Deck;
use App\Models\OracleCard;
use App\Rules\CommandZonePick;
use App\Rules\CommandZonePrinting;
use App\Rules\DifferentCard;
use Illuminate\Validation\Rule;

/**
 * Validation rules for the fields every new deck is created from.
 *
 * Shared by the create-deck form ({@see DecksController::store})
 * and the deck list import ({@see StoreDeckListImportRequest}), so a request
 * to either endpoint is held to the same rules — a hand-crafted import cannot
 * create a deck the form would refuse.
 *
 * "Is a commander required?" comes from the format's profile, never from a
 * list of format names, so a new commander-like format inherits it. The
 * command-zone picks are held to what the format's picker offers
 * ({@see CommandZonePick}). In a format with a signature spell, a partner
 * Oathbreaker (`companion_id`) brings its own signature spell
 * (`partner_signature_spell_id`), required beside it. A command-zone card may
 * bring a printing of its own ({@see self::commandZonePrintings()}).
 */
final class DeckCreationRules
{
    /**
     * @return array<string, array<mixed>>
     */
    public static function for(?CardFormat $format): array
    {
        $profile = $format?->rules();
        $requiresCommander = $profile !== null && $profile->requiresCommander();
        $requiresSignatureSpell = $requiresCommander && $profile->hasSignatureSpell();
        $usesGameChangerList = $profile !== null && $profile->usesGameChangerList();

        return [
            'format' => ['required', 'string', Rule::enum(CardFormat::class)],
            'deck_name' => ['required', 'string', 'max:'.Deck::NAME_MAX],
            'deck_description' => ['nullable', 'string', 'max:'.Deck::DESCRIPTION_MAX],
            'bracket' => $usesGameChangerList
                ? ['nullable', 'integer', 'between:1,5']
                : ['prohibited'],
            'commander_id' => [
                $requiresCommander ? 'required' : 'nullable',
                'string',
                'uuid',
                Rule::exists(OracleCard::class, 'id'),
                ...self::pick($format, $requiresCommander, CommandZonePick::COMMANDER),
            ],
            'companion_id' => [
                'nullable',
                'string',
                'uuid',
                new DifferentCard('commander_id'),
                Rule::exists(OracleCard::class, 'id'),
                ...self::pick($format, $requiresCommander, CommandZonePick::PARTNER),
            ],
            'signature_spell_id' => [
                $requiresSignatureSpell ? 'required' : 'nullable',
                'string',
                'uuid',
                Rule::exists(OracleCard::class, 'id'),
                ...self::pick($format, $requiresSignatureSpell, CommandZonePick::SIGNATURE_SPELL),
            ],
            'partner_signature_spell_id' => self::partnerSignatureSpell($format, $requiresSignatureSpell, $requiresSignatureSpell),
            ...self::commandZonePrintings(),
        ];
    }

    /**
     * `command_zone_printings` (oracle id → printing id): the printing a
     * command-zone card takes in place of its newest — the one a pasted line
     * named, or the one whose flavor name the picker found it by
     * ({@see CommandZonePrinting}).
     *
     * @return array<string, array<mixed>>
     */
    public static function commandZonePrintings(): array
    {
        return [
            'command_zone_printings' => ['nullable', 'array', 'max:4'],
            'command_zone_printings.*' => [new CommandZonePrinting],
        ];
    }

    /**
     * The partner Oathbreaker's signature spell: required beside a partner
     * where the format has signature spells (`$required`), another card than
     * the Oathbreaker's spell, and held to the partner's colours when
     * `$checkPick` — the edit form checks a command zone only once it
     * changed.
     *
     * @return array<mixed>
     */
    public static function partnerSignatureSpell(?CardFormat $format, bool $required, bool $checkPick): array
    {
        return [
            'nullable',
            ...($required ? ['required_with:companion_id'] : []),
            'string',
            'uuid',
            new DifferentCard('signature_spell_id'),
            Rule::exists(OracleCard::class, 'id'),
            ...self::pick($format, $checkPick, CommandZonePick::PARTNER_SIGNATURE_SPELL),
        ];
    }

    /**
     * The {@see CommandZonePick} rule for one slot, where the format has it.
     * Without a command zone the slots are ignored when the deck is saved.
     *
     * @param  CommandZonePick::*  $slot
     * @return list<CommandZonePick>
     */
    public static function pick(?CardFormat $format, bool $hasSlot, string $slot): array
    {
        return $format !== null && $hasSlot ? [new CommandZonePick($format, $slot)] : [];
    }
}
