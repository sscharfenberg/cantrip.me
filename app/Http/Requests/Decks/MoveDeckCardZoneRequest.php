<?php

namespace App\Http\Requests\Decks;

use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Traits\MovesFreedStacks;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Authorises a "move 1 copy to the other zone" operation: deck owner only,
 * card must belong to the deck, and the target zone must differ from the
 * card's current zone (no-op moves get a 422 — this only happens via
 * client tampering since the UI hides the action for that case). Only
 * main, sideboard and maybeboard cards move between those three zones:
 * the command zone and the companion slot have their own endpoints.
 *
 * A copy put into the maybeboard leaves the deck and frees its claim;
 * `move_to` (see {@see MovesFreedStacks}) says where it goes when the page
 * asked.
 */
class MoveDeckCardZoneRequest extends FormRequest
{
    use MovesFreedStacks;

    public function authorize(): bool
    {
        $deck = $this->route('deck');
        $deckCard = $this->route('deckCard');

        return $deck instanceof Deck
            && $deckCard instanceof DeckCard
            && $deck->user_id === $this->user()->id
            && $deckCard->deck_id === $deck->id
            && $deckCard->zone->value !== $this->input('zone');
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $deckCard = $this->route('deckCard');

        return [
            'zone' => [
                'required',
                Rule::in([DeckZone::Main->value, DeckZone::Side->value, DeckZone::Maybe->value]),
                function (string $attribute, mixed $value, Closure $fail) use ($deckCard): void {
                    if ($deckCard instanceof DeckCard && $deckCard->role !== null) {
                        $fail('Command-zone and companion cards move through their own endpoints.');
                    }
                },
            ],
            ...$this->moveToRules(),
        ];
    }
}
