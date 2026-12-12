import type { SetCompletionRow, SetCompletionView, SetProgress } from "Types/setCompletion";

/** How the set completion list is ordered. */
export type SetCompletionSort = "completion" | "owned" | "released" | "name" | "value";

/** Every order, as the sort dropdown lists them. */
export const SET_COMPLETION_SORTS: readonly SetCompletionSort[] = ["completion", "owned", "released", "name", "value"];

/**
 * The progress a view shows: the main set, or the master set where the set
 * has no main set.
 */
export const progressOf = (
    row: { set: SetProgress | null; master: SetProgress },
    view: SetCompletionView
): SetProgress => (view === "set" && row.set !== null ? row.set : row.master);

/** Completion as a fraction 0–1; an empty view counts as complete. */
export const completionOf = (progress: SetProgress): number =>
    progress.total === 0 ? 1 : Math.min(progress.owned / progress.total, 1);

/** Completion as a whole percentage, rounded down so 99.6% never reads 100%. */
export const percentOf = (progress: SetProgress): number => Math.floor(completionOf(progress) * 100);

/**
 * The rows in the chosen order: most complete first (ties: more cards
 * owned, then name), most unique cards owned first (ties: more complete,
 * then name), newest release first (undated last), by name, or most
 * valuable first (ties: name).
 */
export const sortSets = (
    rows: SetCompletionRow[],
    sort: SetCompletionSort,
    view: SetCompletionView
): SetCompletionRow[] => {
    const byName = (a: SetCompletionRow, b: SetCompletionRow): number => a.name.localeCompare(b.name);
    const compare: Record<SetCompletionSort, (a: SetCompletionRow, b: SetCompletionRow) => number> = {
        completion: (a, b) =>
            completionOf(progressOf(b, view)) - completionOf(progressOf(a, view)) ||
            progressOf(b, view).owned - progressOf(a, view).owned ||
            byName(a, b),
        owned: (a, b) =>
            progressOf(b, view).owned - progressOf(a, view).owned ||
            completionOf(progressOf(b, view)) - completionOf(progressOf(a, view)) ||
            byName(a, b),
        released: (a, b) => {
            if (a.released_at === b.released_at) return byName(a, b);
            if (a.released_at === null) return 1;
            if (b.released_at === null) return -1;
            return b.released_at.localeCompare(a.released_at);
        },
        name: byName,
        value: (a, b) => b.value - a.value || byName(a, b)
    };
    return [...rows].sort(compare[sort]);
};

/**
 * The sets a view lists: the master set view every set the user owns a card
 * of, the main set view only those with a card of their main set — a set the
 * user owns only special versions of (a showcase, a borderless card) would
 * read 0 there. A set without a main set shows its master set in both
 * views, so it always has one.
 */
export const setsInView = (rows: SetCompletionRow[], view: SetCompletionView): SetCompletionRow[] =>
    view === "master" ? rows : rows.filter(row => progressOf(row, view).owned > 0);

/** Lower case without accents, so "eclat" finds "Éclat". */
const fold = (text: string): string => text.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();

/**
 * The rows a search keeps: every word of the query in the set's code or
 * name, ignoring case and accents. An empty query keeps every row.
 */
export const filterSets = (rows: SetCompletionRow[], query: string): SetCompletionRow[] => {
    const words = fold(query).split(/\s+/).filter(Boolean);
    if (words.length === 0) return rows;
    return rows.filter(row => {
        const haystack = fold(`${row.code} ${row.name}`);
        return words.every(word => haystack.includes(word));
    });
};
