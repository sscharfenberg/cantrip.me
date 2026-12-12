<?php

namespace App\Http\Requests\Decks;

use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Services\DeckCollectionStatusService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDeckCardAssignedStacksRequest extends FormRequest
{
    /**
     * Only the deck owner may change the assignment, and the deck card
     * must belong to the deck in the route. Assigning a stack is a claim,
     * so it needs explicit tracking (mode C, master switch on) and a card
     * that is part of the deck — the maybeboard holds no claims; clearing
     * the assignment frees a claim and stays allowed in every mode, like
     * the deck card's Unclaim.
     */
    public function authorize(): bool
    {
        $deck = $this->route('deck');
        $deckCard = $this->route('deckCard');

        if (! $deck instanceof Deck
            || ! $deckCard instanceof DeckCard
            || $deck->user_id !== $this->user()->id
            || $deckCard->deck_id !== $deck->id) {
            return false;
        }

        $stackId = $this->input('card_stack_id');

        return $stackId === null || $stackId === ''
            || ($deckCard->zone->isPartOfTheDeck()
                && DeckCollectionStatusService::effectiveMode($this->user(), $deck) === DeckCollectionStatusService::MODE_C);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'card_stack_id' => ['nullable', 'uuid', Rule::exists('card_stacks', 'id')],
        ];
    }

    /**
     * Verify that the chosen stack is usable for this assignment:
     *
     *  - belongs to the requesting user (no claiming someone else's stack);
     *  - matches the deck_card's printing (mode C is printing-faithful —
     *    swap the deck_card's printing first if the user wants a different
     *    one);
     *  - isn't already pivoted to a *different* deck_card (the picker is
     *    replace-style for one deck_card only, never a steal across decks);
     *  - doesn't lie in another deck's deckbox, which holds it for that
     *    deck as availability counts it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $deckCard = $this->route('deckCard');
            $stackId = $this->input('card_stack_id');

            if ($stackId === null || $stackId === '') {
                return;
            }
            // A value that failed its rules must not reach a query: Postgres
            // rejects a malformed uuid with an error (a 500), not an empty result.
            if (! $deckCard instanceof DeckCard || ! is_string($stackId) || $validator->errors()->has('card_stack_id')) {
                return;
            }

            $stack = CardStack::query()->find($stackId);
            if ($stack === null) {
                return;
            }

            if ($stack->user_id !== $this->user()->id) {
                $validator->errors()->add('card_stack_id', __('decks.assign_stack.errors.not_owned'));

                return;
            }
            if ($stack->default_card_id !== $deckCard->default_card_id) {
                $validator->errors()->add('card_stack_id', __('decks.assign_stack.errors.wrong_printing'));

                return;
            }

            $foreignClaim = DB::table('deck_card_card_stack')
                ->where('card_stack_id', $stackId)
                ->where('deck_card_id', '!=', $deckCard->id)
                ->exists();
            if ($foreignClaim) {
                $validator->errors()->add('card_stack_id', __('decks.assign_stack.errors.already_claimed'));

                return;
            }

            $holder = $stack->container_id === null ? null
                : DeckCollectionStatusService::deckboxesOfOtherDecks($stack->user_id, $deckCard->deck_id)[$stack->container_id]['deck_name'] ?? null;
            if ($holder !== null) {
                $validator->errors()->add('card_stack_id', __('decks.assign_stack.errors.held_by_other_deck', ['deck' => $holder]));
            }
        });
    }
}
