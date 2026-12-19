import type { ComputedRef, MaybeRefOrGetter, Ref } from "vue";
import { computed, ref, toValue } from "vue";

/** Cards in an opening hand. */
export const HAND_SIZE = 7;

/** One physical copy in the library or the hand. */
export interface SampleHandCard<T> {
    /** Unique per copy: the row's id and the copy's number. */
    key: string;
    card: T;
}

/**
 * Where the sample game stands: `deciding` — keep or mulligan the hand;
 * `bottom` — kept, choosing the cards the mulligans put on the bottom;
 * `playing` — kept, drawing a card at a time.
 */
export type SampleHandPhase = "deciding" | "bottom" | "playing";

/** Return type of {@link useSampleHand}. */
export type UseSampleHandReturn<T> = {
    /** The library, top card first. */
    library: Ref<SampleHandCard<T>[]>;
    hand: Ref<SampleHandCard<T>[]>;
    phase: Ref<SampleHandPhase>;
    /** Mulligans taken for the hand in front of you. */
    mulligans: Ref<number>;
    /** Cards drawn since keeping. */
    drawn: Ref<number>;
    /** Cards the kept hand puts on the bottom: one per mulligan, the free one excepted. */
    toBottom: ComputedRef<number>;
    /** Keys of the hand's cards chosen for the bottom, in the order chosen. */
    chosen: Ref<string[]>;
    canMulligan: ComputedRef<boolean>;
    /** Enough cards chosen for the bottom: one per mulligan owed, or the whole hand when it holds fewer. */
    canConfirmBottom: ComputedRef<boolean>;
    canDraw: ComputedRef<boolean>;
    /** Shuffle the whole deck and draw a new opening hand: start over. */
    newGame: () => void;
    /** London mulligan: the hand back, shuffle, draw seven again. */
    mulligan: () => void;
    /** Keep the hand; with cards to put on the bottom, choose them first. */
    keep: () => void;
    /** Choose a hand card for the bottom, or take the choice back. */
    toggleBottom: (key: string) => void;
    /** Put the chosen cards on the bottom of the library, in the order chosen. */
    confirmBottom: () => void;
    /** Draw the library's top card. */
    draw: () => void;
};

/** Fisher–Yates, with the random source given, so a test can seed it. */
function shuffle<T>(items: T[], random: () => number): T[] {
    const result = [...items];
    for (let i = result.length - 1; i > 0; i--) {
        const j = Math.floor(random() * (i + 1));
        [result[i], result[j]] = [result[j], result[i]];
    }
    return result;
}

/**
 * A sample hand from a deck: shuffle, draw seven, the London mulligan
 * (shuffle the hand back, draw seven, put one card on the bottom per
 * mulligan once you keep), Commander's free first mulligan as an option,
 * then a card at a time. No battlefield, mana or anything else of a game.
 *
 * @param rows - The library's rows — the main deck only — each with its quantity.
 * @param freeMulligan - Whether the first mulligan puts no card on the bottom.
 * @param random - The random source, `Math.random` unless a test seeds one.
 */
export function useSampleHand<T extends { id: string; quantity: number }>(
    rows: MaybeRefOrGetter<T[]>,
    freeMulligan: MaybeRefOrGetter<boolean>,
    random: () => number = Math.random
): UseSampleHandReturn<T> {
    const library = ref<SampleHandCard<T>[]>([]) as Ref<SampleHandCard<T>[]>;
    const hand = ref<SampleHandCard<T>[]>([]) as Ref<SampleHandCard<T>[]>;
    const phase = ref<SampleHandPhase>("deciding");
    const mulligans = ref(0);
    const drawn = ref(0);
    const chosen = ref<string[]>([]);

    const toBottom = computed(() =>
        Math.min(HAND_SIZE, Math.max(0, mulligans.value - (toValue(freeMulligan) ? 1 : 0)))
    );
    /** Another mulligan is allowed while its hand would keep at least nothing. */
    const canMulligan = computed(
        () => phase.value === "deciding" && mulligans.value + 1 - (toValue(freeMulligan) ? 1 : 0) <= HAND_SIZE
    );
    const canConfirmBottom = computed(
        () => phase.value === "bottom" && chosen.value.length === Math.min(toBottom.value, hand.value.length)
    );
    const canDraw = computed(() => phase.value === "playing" && library.value.length > 0);

    /** Every copy of the deck, shuffled, seven of them in hand. */
    function dealOpeningHand(): void {
        const copies = toValue(rows).flatMap(row =>
            Array.from({ length: row.quantity }, (_, copy) => ({ key: `${row.id}:${copy}`, card: row }))
        );
        const shuffled = shuffle(copies, random);
        hand.value = shuffled.slice(0, HAND_SIZE);
        library.value = shuffled.slice(HAND_SIZE);
        phase.value = "deciding";
        chosen.value = [];
        drawn.value = 0;
    }

    function newGame(): void {
        mulligans.value = 0;
        dealOpeningHand();
    }

    function mulligan(): void {
        if (!canMulligan.value) return;
        mulligans.value++;
        dealOpeningHand();
    }

    function keep(): void {
        if (phase.value !== "deciding") return;
        phase.value = toBottom.value > 0 ? "bottom" : "playing";
    }

    function toggleBottom(key: string): void {
        if (phase.value !== "bottom") return;
        if (chosen.value.includes(key)) {
            chosen.value = chosen.value.filter(chosenKey => chosenKey !== key);
        } else if (chosen.value.length < toBottom.value && hand.value.some(copy => copy.key === key)) {
            chosen.value = [...chosen.value, key];
        }
    }

    function confirmBottom(): void {
        if (!canConfirmBottom.value) return;
        const bottom = chosen.value.map(key => hand.value.find(copy => copy.key === key)!);
        hand.value = hand.value.filter(copy => !chosen.value.includes(copy.key));
        library.value = [...library.value, ...bottom];
        chosen.value = [];
        phase.value = "playing";
    }

    function draw(): void {
        if (!canDraw.value) return;
        const [top, ...rest] = library.value;
        hand.value = [...hand.value, top];
        library.value = rest;
        drawn.value++;
    }

    return {
        library,
        hand,
        phase,
        mulligans,
        drawn,
        toBottom,
        chosen,
        canMulligan,
        canConfirmBottom,
        canDraw,
        newGame,
        mulligan,
        keep,
        toggleBottom,
        confirmBottom,
        draw
    };
}
