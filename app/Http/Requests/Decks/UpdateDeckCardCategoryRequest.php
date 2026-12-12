<?php

namespace App\Http\Requests\Decks;

use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Services\DeckCardService;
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
     * Sideboard and maybeboard cards cannot be assigned to a custom
     * category — the UI hides the "Move to Group" action for them, so
     * reaching this path with a non-null `category_id` while the resulting
     * zone is `side` or `maybe` means the request was tampered with. Plain
     * 422 is enough; no end-user-facing message is needed. The same goes for
     * a category of another deck, and for a zone outside main/side/maybe or
     * a card of the command zone or the companion slot: those move through
     * their own endpoints, which keep `role` and zone together.
     *
     * Dragging a row into or out of the maybeboard says why when it is
     * refused: one with claimed copies goes through the card menu, which
     * asks where freed copies go (the maybeboard holds no claims), and one
     * taken out of it joins the deck under its format's copy limits
     * ({@see DeckCardService::addCopyRefusal()}).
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
                    if ($effectiveZone === DeckZone::Side->value || $effectiveZone === DeckZone::Maybe->value) {
                        $fail('Sideboard and maybeboard cards cannot be assigned to a custom group.');
                    }
                },
            ],
            'zone' => [
                'sometimes',
                Rule::in([DeckZone::Main->value, DeckZone::Side->value, DeckZone::Maybe->value]),
                function (string $attribute, mixed $value, Closure $fail) use ($deck, $deckCard): void {
                    if (! $deckCard instanceof DeckCard || ! $deck instanceof Deck || ! is_string($value)) {
                        return;
                    }
                    if ($deckCard->role !== null) {
                        $fail('Command-zone and companion cards move through their own endpoints.');

                        return;
                    }
                    $target = DeckZone::tryFrom($value);
                    if ($target === null || $target->isPartOfTheDeck() === $deckCard->zone->isPartOfTheDeck()) {
                        return;
                    }
                    if (! $target->isPartOfTheDeck()) {
                        // Claims the page shows are freed through the card
                        // menu, which asks where the copies go; hidden ones
                        // (master switch off) are freed in place by the move.
                        if ($this->user()->collection_integration_enabled && $deckCard->cardStacks()->exists()) {
                            $fail(__('decks.maybeboard.claimed'));
                        }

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
