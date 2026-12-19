/** Cards in an opening hand. */
export const OPENING_HAND = 7;

/** The turns the draw odds table lists. */
export const DRAW_ODDS_TURNS = 8;

/** The "at least" columns of the draw odds table. */
export const DRAW_ODDS_AT_LEAST: readonly number[] = [1, 2, 3];

/** ln(n!) for n = 0…max, summed once rather than multiplied out (C(99, 15) is ~10¹⁶). */
function logFactorials(max: number): number[] {
    const table = [0];
    for (let n = 1; n <= max; n++) table.push(table[n - 1] + Math.log(n));
    return table;
}

/**
 * The chance to draw at least `atLeast` of `successes` cards when drawing
 * `draws` cards from a library of `population` (hypergeometric, without
 * replacement). Draws beyond the library count as the whole library.
 *
 * @returns A probability between 0 and 1.
 */
export function chanceToDrawAtLeast(population: number, successes: number, draws: number, atLeast: number): number {
    const seen = Math.min(draws, population);
    if (atLeast <= 0) return 1;
    if (successes < atLeast || seen < atLeast) return 0;

    const lnFact = logFactorials(population);
    const lnChoose = (n: number, k: number): number => lnFact[n] - lnFact[k] - lnFact[n - k];
    const lnTotal = lnChoose(population, seen);

    // 1 − P(fewer than atLeast), each term C(K, i) · C(N − K, n − i) / C(N, n).
    let fewer = 0;
    for (let i = 0; i < atLeast; i++) {
        if (seen - i > population - successes || seen - i < 0) continue;
        fewer += Math.exp(lnChoose(successes, i) + lnChoose(population - successes, seen - i) - lnTotal);
    }

    return Math.min(1, Math.max(0, 1 - fewer));
}

/** Cards seen by the end of a turn's draw: the opening hand, then one a turn — none on turn 1 on the play. */
export function cardsSeenBy(turn: number, onThePlay: boolean): number {
    return OPENING_HAND + turn - (onThePlay ? 1 : 0);
}

/** One row of the draw odds table. */
export interface DrawOddsRow {
    turn: number;
    /** Cards seen by then. */
    seen: number;
    /** The chance per "at least" column, in {@link DRAW_ODDS_AT_LEAST} order. */
    chances: number[];
}

/**
 * The draw odds table: for turns 1 to {@link DRAW_ODDS_TURNS}, the chance
 * to have drawn at least 1, 2 and 3 of `successes` cards out of a library
 * of `population`.
 */
export function drawOddsTable(population: number, successes: number, onThePlay: boolean): DrawOddsRow[] {
    return Array.from({ length: DRAW_ODDS_TURNS }, (_, index) => {
        const turn = index + 1;
        const seen = cardsSeenBy(turn, onThePlay);
        return {
            turn,
            seen,
            chances: DRAW_ODDS_AT_LEAST.map(atLeast => chanceToDrawAtLeast(population, successes, seen, atLeast))
        };
    });
}
