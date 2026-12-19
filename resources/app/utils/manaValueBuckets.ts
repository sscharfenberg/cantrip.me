/** One deck's average mana value, as the decks page's stats ship it. */
export interface DeckManaValue {
    id: string;
    name: string;
    /** Color identity ("RW"), null for a colorless deck. */
    colors: string | null;
    /** Average mana value of the deck's spells, two decimals. */
    average: number;
}

/** One bar of the chart: the decks whose average lies in [from, from + step). */
export interface ManaValueBucket {
    from: number;
    decks: DeckManaValue[];
}

/** The chart's step: one bar per half mana value. */
export const MANA_VALUE_STEP = 0.5;

/**
 * Sort decks into bars of half a mana value, from the lowest average's bar
 * to the highest's, the bars between them kept even when empty so the
 * axis stays even. Each bar lists its decks lowest average first.
 */
export function bucketDeckManaValues(decks: DeckManaValue[]): ManaValueBucket[] {
    if (decks.length === 0) return [];

    // Halving and doubling are exact in binary floating point: no drift.
    const step = MANA_VALUE_STEP;
    const indexes = decks.map(deck => Math.floor(deck.average / step));
    const lowest = Math.min(...indexes);
    const highest = Math.max(...indexes);

    return Array.from({ length: highest - lowest + 1 }, (_, offset) => ({
        from: (lowest + offset) * step,
        decks: decks
            .filter((_, position) => indexes[position] === lowest + offset)
            .sort((a, b) => a.average - b.average || a.name.localeCompare(b.name))
    }));
}
