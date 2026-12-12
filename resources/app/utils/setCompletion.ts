import type { SetCompletionRow, SetCompletionView, SetProgress } from "Types/setCompletion";

/** How the set completion list is ordered. */
export type SetCompletionSort = "completion" | "released" | "name";

/**
 * The progress a view shows: the set as printed, or the master set where
 * Scryfall knows no printed size.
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
 * owned, then name), newest release first (undated last), or by name.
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
        released: (a, b) => {
            if (a.released_at === b.released_at) return byName(a, b);
            if (a.released_at === null) return 1;
            if (b.released_at === null) return -1;
            return b.released_at.localeCompare(a.released_at);
        },
        name: byName
    };
    return [...rows].sort(compare[sort]);
};
