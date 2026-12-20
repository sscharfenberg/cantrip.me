import { computed, ref, type ComputedRef, type Ref } from "vue";
import type { DeckCombo, DeckCombosResponse } from "Types/deckCombos.ts";

export type UseDeckCombosReturn = {
    /** The combos the deck holds: every card in the deck. */
    held: ComputedRef<DeckCombo[]>;
    /** The combos the deck is short of: a card or more missing. */
    missing: ComputedRef<DeckCombo[]>;
    /** Whether Commander Spellbook knows more combos than these. */
    more: Ref<boolean>;
    loaded: Ref<boolean>;
    loading: Ref<boolean>;
    failed: Ref<boolean>;
    /** Whether the failure was the lookup's own limit (429) rather than Commander Spellbook. */
    throttled: Ref<boolean>;
    /** Ask for the deck's combos; asked again while a lookup runs, it asks once more after it. */
    load: () => Promise<void>;
    /** A card is in the deck now: its combos move to those the deck holds once nothing else is missing. */
    markInDeck: (oracleId: string) => void;
};

/**
 * A deck's combos (`GET /api/decks/{deck}/combos`), asked once the section opens and again when the
 * deck's cards change. Adding a missing card from a combo marks it in the deck at once, before the
 * new answer is in.
 */
export function useDeckCombos(deckId: () => string): UseDeckCombosReturn {
    const combos = ref<DeckCombo[]>([]);
    const more = ref(false);
    const loaded = ref(false);
    const loading = ref(false);
    const failed = ref(false);
    const throttled = ref(false);
    /** The deck changed while a lookup ran, so its answer may describe the old list. */
    let askAgain = false;

    async function load(): Promise<void> {
        if (loading.value) {
            askAgain = true;
            return;
        }
        loading.value = true;
        failed.value = false;
        throttled.value = false;
        try {
            const response = await fetch(`/api/decks/${deckId()}/combos`, { headers: { Accept: "application/json" } });
            if (!response.ok) {
                throttled.value = response.status === 429;
                throw new Error(String(response.status));
            }
            const data = (await response.json()) as DeckCombosResponse;
            combos.value = data.combos;
            more.value = data.more;
            loaded.value = true;
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
        if (askAgain) {
            askAgain = false;
            await load();
        }
    }

    function markInDeck(oracleId: string): void {
        combos.value = combos.value.map(combo => ({
            ...combo,
            cards: combo.cards.map(card => (card.oracle_id === oracleId ? { ...card, in_deck: true } : card))
        }));
    }

    const isHeld = (combo: DeckCombo): boolean => combo.cards.every(card => card.in_deck);

    return {
        held: computed(() => combos.value.filter(isHeld)),
        missing: computed(() => combos.value.filter(combo => !isHeld(combo))),
        more,
        loaded,
        loading,
        failed,
        throttled,
        load,
        markInDeck
    };
}
