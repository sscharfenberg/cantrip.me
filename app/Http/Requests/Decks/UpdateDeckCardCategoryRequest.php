<?php

namespace App\Http\Requests\Decks;

use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDeckCardCategoryRequest extends FormRequest
{
    /**
     * The user may reassign a card's category only on their own deck,
     * and only for a card that belongs to that deck.
     */
    public function authorize(): bool
    {
        $deck = $this->route('deck');
        $deckCard = $this->route('deckCard');

        return $deck instanceof Deck
            && $deckCard instanceof DeckCard
            && $deck->user_id === $this->user()->id
            && $deckCard->deck_id === $deck->id;
    }

    /**
     * Accepts an optional `zone` alongside the category so drag+drop to
     * the sideboard bucket can flip main↔side in one call. When absent
     * the controller leaves the zone untouched.
     *
     * Sideboard cards cannot be assigned to a custom category — the UI
     * hides the "Move to Group" action for them, so reaching this path
     * with a non-null `category_id` while the resulting zone is `side`
     * means the request was tampered with. Plain 422 is enough; no
     * end-user-facing message is needed. The same goes for a category of
     * another deck, and for a zone outside main/side/maybe or a card of the
     * command zone or the companion slot: those move through their own
     * endpoints, which keep `role` and zone together.
     *
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $deck = $this->route('deck');
        $deckCard = $this->route('deckCard');

        return [
            'category_id' => [
                'nullable',
                'uuid',
                Rule::exists('deck_categories', 'id')->where('deck_id', $deck instanceof Deck ? $deck->id : null),
                function (string $attribute, mixed $value, Closure $fail) use ($deckCard): void {
                    if ($value === null) {
                        return;
                    }
                    if ($deckCard instanceof DeckCard && $deckCard->role !== null) {
                        $fail('Command-zone and companion cards cannot join a custom group.');

                        return;
                    }
                    $effectiveZone = $this->input('zone', $deckCard?->zone->value);
                    if ($effectiveZone === DeckZone::Side->value) {
                        $fail('Sideboard cards cannot be assigned to a custom group.');
                    }
                },
            ],
            'zone' => [
                'sometimes',
                Rule::in([DeckZone::Main->value, DeckZone::Side->value, DeckZone::Maybe->value]),
                function (string $attribute, mixed $value, Closure $fail) use ($deckCard): void {
                    if ($deckCard instanceof DeckCard && $deckCard->role !== null) {
                        $fail('Command-zone and companion cards move through their own endpoints.');
                    }
                },
            ],
        ];
    }
}
