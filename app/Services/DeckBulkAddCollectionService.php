<?php

namespace App\Services;

use App\Enums\DeckState;
use App\Models\CardStack;
use App\Models\Deck;
use App\Models\DeckCard;
use Illuminate\Support\Facades\DB;

/**
 * Owner-only "Add all cards to collection" action — surfaced from the deck
 * actions menu. For every deck card with copies no stack claims yet
 * ({@see DeckCard::openCopies}), mints a fresh card_stack of the same
 * printing for those copies, attaches it via the deck_card_card_stack
 * pivot, and (optionally) flips the deck to Built. A partly claimed row
 * gets a stack for the rest only; command-zone cards and the companion
 * are ordinary deck_cards rows, so one loop covers every card.
 *
 * Always creates fresh stacks (no merge into existing ones) — the user's
 * intent is "bulk-claim everything in this deck", and merging could hit
 * stacks already claimed by another deck. Each stack is minted as the deck
 * card plans its copies — finish, language, proxy
 * ({@see DeckCardCopiesService}) — with `condition=null`, the same as the
 * finalize wizard's "bought new" path.
 *
 * Pins `decks.collection_mode = 'C'` whenever at least one pivot row is
 * written, mirroring {@see DeckFinalizeService::persistAssignments}.
 */
class DeckBulkAddCollectionService
{
    /**
     * @return array{stacks_created: int, cards_added: int}
     */
    public static function addAll(Deck $deck, ?string $containerId, bool $setBuilt): array
    {
        return DB::transaction(function () use ($deck, $containerId, $setBuilt): array {
            $deckCards = $deck->deckCards()
                ->partOfTheDeck()
                ->where('quantity', '>', 0)
                ->with('cardStacks:id,amount')
                ->lockForUpdate()
                ->get();

            $stacksCreated = 0;
            $cardsAdded = 0;

            foreach ($deckCards as $deckCard) {
                $open = $deckCard->openCopies();
                if ($open === 0) {
                    continue;
                }

                $stack = CardStack::create([
                    'user_id' => $deck->user_id,
                    'default_card_id' => $deckCard->default_card_id,
                    'container_id' => $containerId,
                    'amount' => $open,
                    ...$deckCard->planAttributes(),
                    'condition' => null,
                ]);
                $deckCard->cardStacks()->attach($stack->id);
                $stacksCreated++;
                $cardsAdded += $open;
            }

            $updates = [];
            if ($stacksCreated > 0 && $deck->collection_mode !== 'C') {
                $updates['collection_mode'] = 'C';
            }
            if ($setBuilt && $deck->state !== DeckState::Built) {
                $updates['state'] = DeckState::Built->value;
            }
            if ($updates !== []) {
                $deck->update($updates);
            }

            return [
                'stacks_created' => $stacksCreated,
                'cards_added' => $cardsAdded,
            ];
        });
    }
}
