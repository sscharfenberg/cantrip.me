<?php

namespace App\Http\Requests\Decks;

use App\Models\Deck;
use App\Models\OracleCard;
use App\Rules\CommandZonePick;
use App\Rules\DifferentCard;
use App\Traits\MovesFreedStacks;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Authorises replacing a deck's command zone. Only the deck's owner may
 * change it. The picks are held to what the format's picker offers
 * ({@see CommandZonePick}), as on the create and edit forms, and may bring
 * a printing each ({@see DeckCreationRules::commandZonePrintings()}).
 */
class ChangeDeckCommandZoneRequest extends FormRequest
{
    use MovesFreedStacks;

    public function authorize(): bool
    {
        $deck = $this->route('deck');

        return $deck instanceof Deck && $deck->user_id === $this->user()->id;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        /** @var Deck $deck */
        $deck = $this->route('deck');
        $profile = $deck->format->rules();

        return [
            'commander_id' => [
                'required',
                'string',
                'uuid',
                Rule::exists(OracleCard::class, 'id'),
                ...DeckCreationRules::pick($deck->format, $profile->requiresCommander(), CommandZonePick::COMMANDER),
            ],
            'companion_id' => [
                'nullable',
                'string',
                'uuid',
                new DifferentCard('commander_id'),
                Rule::exists(OracleCard::class, 'id'),
                ...DeckCreationRules::pick($deck->format, $profile->requiresCommander(), CommandZonePick::PARTNER),
            ],
            'signature_spell_id' => [
                $profile->hasSignatureSpell() ? 'required' : 'nullable',
                'string',
                'uuid',
                Rule::exists(OracleCard::class, 'id'),
                ...DeckCreationRules::pick($deck->format, $profile->hasSignatureSpell(), CommandZonePick::SIGNATURE_SPELL),
            ],
            'partner_signature_spell_id' => DeckCreationRules::partnerSignatureSpell($deck->format, $profile->hasSignatureSpell(), $profile->hasSignatureSpell()),
            ...DeckCreationRules::commandZonePrintings(),
            ...$this->moveToRules(),
        ];
    }
}
