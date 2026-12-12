<?php

namespace App\Http\Requests\Decks;

use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\DeckCategory;
use App\Services\DeckCardService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class StoreDeckCategoryRequest extends FormRequest
{
    /**
     * The user may create a category only on their own deck.
     */
    public function authorize(): bool
    {
        $deck = $this->route('deck');

        return $deck instanceof Deck && $deck->user_id === $this->user()->id;
    }

    /**
     * A card dropped on the new group joins the main deck. One taken out of
     * the maybeboard that way joins the deck under its format's copy limits
     * ({@see DeckCardService::addCopyRefusal()}), as when it is dragged onto
     * any other main-deck group.
     *
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $deck = $this->route('deck');

        return [
            'group_name' => ['required', 'string', 'max:'.DeckCategory::NAME_MAX],
            'card_id' => [
                'nullable',
                'uuid',
                'exists:deck_cards,id',
                function (string $attribute, mixed $value, Closure $fail) use ($deck): void {
                    if (! $deck instanceof Deck || ! is_string($value) || ! Str::isUuid($value)) {
                        return;
                    }
                    $deckCard = DeckCard::query()->where('deck_id', $deck->id)->find($value);
                    if ($deckCard === null || $deckCard->zone->isPartOfTheDeck()) {
                        return;
                    }
                    $refusal = DeckCardService::addCopyRefusal($deck, $deckCard->oracleCard, $deckCard->quantity);
                    if ($refusal !== null) {
                        $fail(__('decks.add_refused.'.$refusal->value));
                    }
                },
            ],
        ];
    }
}
